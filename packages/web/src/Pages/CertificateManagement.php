<?php
/**
 * Client Certificates page.
 *
 * PHP version 7.4+
 *
 * @category CertificateManagement
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Pages;

use FOG\Auth\Authorization;
use FOG\Base\FOGPage;
use FOG\Items\Bundle;
use FOG\Items\BundleItem;
use FOG\Items\Certificate;
use FOG\Items\Group;
use FOG\Managers\BundleItemManager;
use FOG\Managers\CertificateAssociationManager;
use FOG\Managers\CertificateManager;
use FOG\Managers\GroupCertificateAssociationManager;
use FOG\Router\HTTPResponseCodes;
use FOG\Router\Route;
use FOG\Util\HardwareCatalogJson;
use FOG\Util\UploadLimit;

/**
 * The CA certificates for the computers (#4440, ADR 0073).
 *
 * An administrator uploads a certificate and gives it a name. Everything else
 * on the page comes from the certificate, and only the name and the
 * description can change later.
 *
 * @category CertificateManagement
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class CertificateManagement extends FOGPage
{
    /**
     * The node that uses this class
     *
     * @var string
     */
    public $node = 'certificate';
    /**
     * Initializes the page
     *
     * @param string $name the name to construct with
     *
     * @return void
     */
    public function __construct($name = '')
    {
        $this->name = _('Client Certificate Management');
        parent::__construct($name ?: $this->name);
        $this->headerData = [
            _('Name'),
            _('Kind'),
            _('Subject'),
            _('Ends')
        ];
        $this->attributes = [[], [], [], []];
    }
    /**
     * The title of the create dialog (FOGPage::process()), as a whole
     * phrase. Protected, so no request can name it as a sub.
     *
     * @return string
     */
    protected function createModalTitle()
    {
        return _('Create New Client Certificate');
    }
    /**
     * The list page: the shared grid shell. The rows come from getList().
     *
     * @param mixed ...$args unused
     *
     * @return void
     */
    public function index(...$args)
    {
        $this->title = _('All Client Certificates');
        $this->indexDivDisplay();
    }
    /**
     * The words for a certificate that ended or ends soon, or ''.
     *
     * @param string $state Certificate::endState()
     *
     * @return string
     */
    private static function _endLabel(string $state): string
    {
        $labels = ['ended' => _('Ended'), 'soon' => _('Ends soon')];
        return $labels[$state] ?? '';
    }
    /**
     * Every certificate, as JSON for the list. The certificate itself is not
     * in it.
     *
     * @return void
     */
    public function getList()
    {
        $data = [];
        foreach (
            HardwareCatalogJson::rows(
                'SELECT `certID`, `certName`, `certKind`, `certSubject`, `certValidTo` '
                . 'FROM `certificates` ORDER BY `certName`'
            ) as $row
        ) {
            $state = Certificate::endState((string)$row['certValidTo']);
            $data[] = [
                'id' => (int)$row['certID'],
                'name' => (string)$row['certName'],
                'kind' => Certificate::kindLabel((string)$row['certKind']),
                'subject' => (string)$row['certSubject'],
                'ends' => self::toDisplay($row['certValidTo'])->format(self::displayFormat('date')),
                'endsOrder' => (string)$row['certValidTo'],
                'endState' => $state,
                'endLabel' => self::_endLabel($state)
            ];
        }
        $this->jsonSend(...HardwareCatalogJson::listing($data));
    }
    /**
     * How many hosts lose the selected certificates, for the delete dialog of
     * the list.
     *
     * @return void
     */
    public function getDeleteImpact()
    {
        $given = filter_input(INPUT_GET, 'ids', FILTER_DEFAULT, FILTER_REQUIRE_ARRAY);
        $ids = self::positiveIntIds((array)$given);
        $this->jsonSend(200, json_encode(['hosts' => Certificate::hostsReached($ids)]));
    }
    /**
     * The fields of the create form and the General tab.
     *
     * @param bool $isNew whether this is the create form
     *
     * @return array
     */
    private function _fields($isNew)
    {
        $labelClass = 'col-sm-3 col-form-label';
        $fields = [
            self::makeLabel(
                $labelClass,
                'certificate',
                _('Name')
            ) => self::makeInput(
                'form-control certificatename-input',
                'certificate',
                _('Name'),
                'text',
                'certificate',
                $isNew ? '' : (string)$this->obj->get('name'),
                true,
                false,
                -1,
                250,
                self::fogFieldIf(!$isNew, 'name')
            ),
            self::makeLabel(
                $labelClass,
                'description',
                _('Description')
            ) => self::makeTextarea(
                'form-control certificatedescription-input',
                'description',
                _('Description'),
                'description',
                $isNew ? '' : (string)$this->obj->get('description'),
                false,
                false,
                self::fogFieldIf(!$isNew, 'description')
            )
        ];
        if ($isNew) {
            $fields[self::makeLabel(
                $labelClass,
                'certificatefile',
                _('Certificate file')
            )] = self::makeInput(
                'form-control',
                'certificatefile',
                '',
                'file',
                'certificatefile',
                '',
                true,
                false,
                -1,
                -1,
                self::fogNoField() . ' accept=".pem,.crt,.cer,.der"'
            )
                . '<p class="form-text">'
                . \Initiator::e(
                    _(
                        'One CA certificate, as PEM or DER. FOG reads the '
                        . 'kind, the names and the dates from it. Never '
                        . 'upload a private key: FOG refuses it.'
                    )
                )
                . '</p>';
        }
        return $fields;
    }
    /**
     * Builds the create-form fields (shared by add() and addModal()).
     *
     * @return array
     */
    protected function _addFields()
    {
        return $this->_fields(true);
    }
    /**
     * Create a new certificate.
     *
     * @return void
     */
    public function add()
    {
        $this->renderAddForm(
            'certificate',
            _('Create New Client Certificate'),
            'CERTIFICATE_ADD_FIELDS',
            'Certificate',
            null,
            'multipart/form-data'
        );
    }
    /**
     * Create a new certificate, as the modal of the list page.
     *
     * @return void
     */
    public function addModal()
    {
        $this->renderAddModalForm(
            'certificate',
            'CERTIFICATE_ADD_FIELDS',
            'Certificate',
            null,
            'multipart/form-data'
        );
    }
    /**
     * The bytes of the uploaded file. PHP removes the file at the end of the
     * request, so a refused one stays nowhere.
     *
     * @param bool $serverFault set when the server could not take the file
     *
     * @throws \Exception when there is no file
     *
     * @return string
     */
    private static function _uploaded(&$serverFault): string
    {
        $file = $_FILES['certificatefile'] ?? [];
        $error = $file['error'] ?? UPLOAD_ERR_NO_FILE;
        $error = is_int($error) ? $error : UPLOAD_ERR_NO_FILE;
        if (UPLOAD_ERR_NO_FILE === $error) {
            throw new \Exception(_('Choose a certificate file.'));
        }
        if (UPLOAD_ERR_OK !== $error) {
            $serverFault = UploadLimit::isServerFault($error);
            throw new \Exception(UploadLimit::errorMessage($error, _('Certificate file')));
        }
        if (!is_uploaded_file((string)$file['tmp_name'])) {
            throw new \Exception(_('Choose a certificate file.'));
        }
        // One byte more than the limit, so a larger file is refused.
        return (string)file_get_contents(
            (string)$file['tmp_name'],
            false,
            null,
            0,
            Certificate::MAX_FILE_BYTES + 1
        );
    }
    /**
     * Stores the uploaded certificate.
     *
     * @return void
     */
    public function addPost()
    {
        $this->handleAddPost(
            'Certificate',
            'CERTIFICATE_ADD',
            _('Certificate added!'),
            _('Certificate Create Success'),
            _('Certificate Create Fail'),
            function (&$serverFault) {
                // First: a refused file goes no further.
                $der = Certificate::accept(self::_uploaded($serverFault));
                $name = trim((string)filter_input(INPUT_POST, 'certificate'));
                if ((new CertificateManager())->exists($name)) {
                    throw new \Exception(_('A certificate already exists with this name!'));
                }
                $Certificate = (new Certificate())
                    ->set('name', $name)
                    ->set('description', trim((string)filter_input(INPUT_POST, 'description')))
                    ->set('der', $der)
                    ->set('createdBy', self::$FOGUser->get('name'));
                if (!self::savePlainInsert($Certificate, _('Add certificate failed!'))) {
                    $serverFault = true;
                    throw new \Exception(_('Add certificate failed!'));
                }
                return $Certificate;
            }
        );
    }
    /**
     * Displays the General tab: the two fields that can change, and what FOG
     * read from the certificate.
     *
     * @return void
     */
    public function certificateGeneral()
    {
        $fields = $this->_fields(false);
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
            'CERTIFICATE_GENERAL_FIELDS',
            [
                'fields' => &$fields,
                'buttons' => &$buttons,
                'Certificate' => &$this->obj
            ]
        );
        $rendered = self::formFields($fields);
        unset($fields);
        $this->renderGeneralForm('certificate', $rendered, $buttons);
        $this->_certificateCard();
    }
    /**
     * Prints the fields of the certificate. Nothing in it can be edited.
     *
     * @return void
     */
    private function _certificateCard(): void
    {
        $end = (string)$this->obj->get('validTo');
        $state = Certificate::endState($end);
        $mark = '' === $state
            ? ''
            : ' <span class="badge ' . ('ended' === $state ? 'text-bg-danger' : 'text-bg-warning') . '">'
                . \Initiator::e(self::_endLabel($state)) . '</span>';
        $code = function ($key) {
            return '<code class="text-break">' . \Initiator::e((string)$this->obj->get($key)) . '</code>';
        };
        // Always stored in UTC, also a date from before the server kept UTC. So
        // dateOrNever(), which doubts an old date, is wrong here.
        // A value that is no date shows as it is, and the page still renders.
        $date = function ($value) {
            return self::validDate($value)
                ? self::toDisplay($value)->format(self::displayFormat('datetime'))
                : (string)$value;
        };
        $rows = [
            [_('Kind'), \Initiator::e(Certificate::kindLabel((string)$this->obj->get('kind')))],
            [_('Subject'), \Initiator::e((string)$this->obj->get('subject'))],
            [_('Issuer'), \Initiator::e((string)$this->obj->get('issuer'))],
            [_('Serial number'), $code('serial')],
            [_('SHA-256'), $code('sha256')],
            [
                _('Valid from'),
                \Initiator::e($date($this->obj->get('validFrom')))
            ],
            [_('Valid to'), \Initiator::e($date($end)) . $mark]
        ];
        echo '<div class="card card-primary card-outline" id="certificate-read">';
        echo '<div class="card-header"><h4 class="card-title">' . _('Certificate') . '</h4></div>';
        echo '<div class="card-body"><table class="table table-sm mb-0"><tbody>';
        foreach ($rows as $row) {
            echo '<tr><th scope="row" class="text-nowrap">' . \Initiator::e($row[0]) . '</th>'
                . '<td class="text-break">' . $row[1] . '</td></tr>';
        }
        echo '</tbody></table></div>';
        echo '</div>';
    }
    /**
     * General tab post: the name and the description.
     *
     * @return void
     */
    public function certificateGeneralPost()
    {
        self::checkAuthAndCSRF();
        $name = trim((string)filter_input(INPUT_POST, 'certificate'));
        if ($name !== (string)$this->obj->get('name')
            && (new CertificateManager())->exists($name, $this->obj->get('id'))
        ) {
            throw new \Exception(_('A certificate already exists with this name!'));
        }
        $this->obj
            ->set('name', $name)
            ->set('description', trim((string)filter_input(INPUT_POST, 'description')));
    }
    /**
     * The tabs of who gets the certificate. Each needs the right to see that
     * kind of object, and a change needs its edit right and certificate.edit.
     *
     * @return array type => [tab name, column header, list sub, title, help]
     */
    private function _grantTabs(): array
    {
        return [
            'host' => [
                _('Hosts'),
                _('Host Name'),
                _('Certificate Host Assignment'),
                _('Each host ticked here gets the certificate.')
            ],
            'group' => [
                _('Groups'),
                _('Group Name'),
                _('Certificate Group Assignment'),
                _('Each member of a group ticked here gets the certificate, also a host that joins later.')
            ],
            'bundle' => [
                _('Bundles'),
                _('Bundle Name'),
                _('Certificate Bundle Assignment'),
                _(
                    'A bundle gives its certificate to every host that gets it: '
                    . 'its hosts, each member of its groups, and each host of a '
                    . 'hardware model that it is granted to.'
                )
            ]
        ];
    }
    /**
     * Prints one of those tabs.
     *
     * @param string $type host, group or bundle
     *
     * @return void
     */
    private function _grantTab(string $type): void
    {
        list(, $header, $title, $help) = $this->_grantTabs()[$type];
        $mayGrant = Authorization::can('certificate.edit');
        if (!$mayGrant) {
            $help .= ' ' . Certificate::grantRefusal();
        }
        $may = $mayGrant && Authorization::can($type . '.edit');
        $this->renderAssocTab(
            "certificate-$type",
            $title,
            $header,
            $type,
            'btn btn-primary float-end',
            \Initiator::e($help),
            '',
            '',
            true,
            '',
            !$may
        );
        if ('bundle' === $type) {
            echo self::addDialog(
                'certificate-bundle-dialog',
                _('Add the certificate to the bundles'),
                _(
                    'Each selected bundle then holds a client certificate. Only '
                    . 'a user with the permission certificate.edit can grant '
                    . 'such a bundle to a host, a group or a hardware model, or '
                    . 'remove it from one.'
                )
            );
        }
    }
    /**
     * The posted add or remove of one of those tabs, as one write.
     *
     * Every selected object is checked before anything is written.
     *
     * @param string $type host, group or bundle
     *
     * @throws \Exception code 403 or 404
     *
     * @return void
     */
    private function _grantPost(string $type): void
    {
        self::checkAuthAndCSRF();
        $adding = isset($_POST['confirmadd']);
        if (!$adding && !isset($_POST['confirmdel'])) {
            return;
        }
        $field = $adding ? 'additems' : 'remitems';
        $posted = filter_input_array(INPUT_POST, [$field => ['flags' => FILTER_REQUIRE_ARRAY]]);
        $ids = self::positiveIntIds((array)($posted[$field] ?? []));
        $certificateID = (int)$this->obj->get('id');
        if (!$ids || $certificateID < 1) {
            return;
        }
        Authorization::assertActorPermission(
            $type . '.edit',
            _('You do not have permission to change these.')
        );
        Certificate::assertGrantable([$certificateID]);
        foreach ($ids as $id) {
            if (!Authorization::objectInScope($type, $id)) {
                throw new \Exception(
                    _('The selected item does not exist.'),
                    HTTPResponseCodes::HTTP_NOT_FOUND
                );
            }
            if ('group' === $type && (new Group($id))->hasMembersOutsideScope()) {
                throw new \Exception(
                    _('A group has a host outside your sites, so you cannot change what it gets.'),
                    HTTPResponseCodes::HTTP_FORBIDDEN
                );
            }
            if ('bundle' === $type) {
                (new Bundle($id))->assertItemsChangeable();
            }
        }
        if (!$adding) {
            $where = [
                'host' => ['certificateassociation', ['certificateID' => $certificateID, 'hostID' => $ids]],
                'group' => ['groupcertificateassociation', ['certificateID' => $certificateID, 'groupID' => $ids]],
                'bundle' => [
                    'bundleitem',
                    ['bundleID' => $ids, 'type' => BundleItem::TYPE_CERTIFICATE, 'itemID' => $certificateID]
                ]
            ][$type];
            Route::deletemass(...$where);
            return;
        }
        $rows = [];
        foreach ($ids as $id) {
            $rows[] = 'bundle' === $type
                ? [$id, BundleItem::TYPE_CERTIFICATE, $certificateID]
                : [$id, $certificateID];
        }
        if ('host' === $type) {
            (new CertificateAssociationManager())->insertBatch(['hostID', 'certificateID'], $rows);
        } elseif ('group' === $type) {
            (new GroupCertificateAssociationManager())->insertBatch(['groupID', 'certificateID'], $rows);
        } else {
            self::$DB->transaction(static function () use ($certificateID, $rows): void {
                Certificate::lockForBundleAssignment($certificateID);
                (new BundleItemManager())->insertBatch(['bundleID', 'type', 'itemID'], $rows);
            });
        }
    }
    /**
     * One list of those tabs.
     *
     * @param string $type       host, group or bundle
     * @param string $listType   the association class
     * @param string $assocTable its table
     * @param string $itemKey    the key of the listed object
     * @param string $itemColumn the column of that object
     * @param string $owner      the certificate column
     * @param string $joinExtra  as for assocItemsList()
     *
     * @return void
     */
    private function _grantList(
        string $type,
        string $listType,
        string $assocTable,
        string $itemKey,
        string $itemColumn,
        string $owner,
        string $joinExtra = ''
    ): void {
        Authorization::assertActorPermission(
            $type . '.view',
            _('You do not have permission to see these.')
        );
        $this->assocItemsList(
            $type,
            $listType,
            $assocTable,
            $itemKey,
            "`$assocTable`.`$itemColumn`",
            "`$assocTable`.`$owner`",
            [
                [
                    'db' => 'certificateAssoc',
                    'dt' => 'association',
                    'removeFromQuery' => true
                ]
            ],
            null,
            $joinExtra
        );
    }
    /**
     * The hosts list, flagged with the ones granted the certificate.
     *
     * @return void
     */
    public function getHostsList()
    {
        $this->_grantList(
            'host',
            'certificateassociation',
            'certificateAssoc',
            '`hosts`.`hostID`',
            'caHostID',
            'caCertificateID'
        );
    }
    /**
     * The groups list, flagged the same way.
     *
     * @return void
     */
    public function getGroupsList()
    {
        $this->_grantList(
            'group',
            'groupcertificateassociation',
            'groupCertificateAssoc',
            '`groups`.`groupID`',
            'gcaGroupID',
            'gcaCertificateID'
        );
    }
    /**
     * The bundles list, flagged with the ones that hold the certificate.
     *
     * @return void
     */
    public function getBundlesList()
    {
        $this->_grantList(
            'bundle',
            'bundleitem',
            'bundleItems',
            '`bundles`.`bID`',
            'biBundleID',
            'biItemID',
            "`bundleItems`.`biType` = '" . BundleItem::TYPE_CERTIFICATE . "'"
        );
    }
    /**
     * What the hosts of the user's sites last reported for the certificate.
     * Read only. A host with no report has no row.
     *
     * @return void
     */
    public function certificateResults()
    {
        $scope = Authorization::scopedObjectIDs('host');
        $visible = null === $scope ? null : array_flip(array_map('intval', (array)$scope));
        $rows = '';
        foreach (
            HardwareCatalogJson::rows(
                'SELECT `cstHostID`, `hostName`, `cstOS`, `cstStatus`, `cstReason`, `cstChecked` '
                . 'FROM `certificateStatus` INNER JOIN `hosts` ON `hostID` = `cstHostID` '
                . 'WHERE `cstCertificateID` = ? ORDER BY `hostName`, `cstOS`',
                [(int)$this->obj->get('id')]
            ) as $row
        ) {
            $hostID = (int)$row['cstHostID'];
            if (null !== $visible && !isset($visible[$hostID])) {
                continue;
            }
            $rows .= '<tr><td>' . self::entityLink('host', $hostID, $row['hostName']) . '</td>'
                . self::certificateResultCells($row) . '</tr>';
        }
        echo '<div class="card card-primary card-outline">';
        echo '<div class="card-header"><h4 class="card-title">'
            . \Initiator::e(_('Results of the hosts'))
            . '</h4></div>';
        echo '<div class="card-body">';
        echo self::listTable(
            'certificate-results-table',
            [_('Host'), _('System'), _('Result'), _('Reason'), _('Reported')],
            $rows
        );
        echo '</div>';
        echo '</div>';
    }
    /**
     * The edit display method
     *
     * @return void
     */
    public function edit()
    {
        $tabData = [
            [
                'name' => _('General'),
                'id' => 'certificate-general',
                'generator' => function () {
                    $this->certificateGeneral();
                }
            ]
        ];
        $grants = [];
        foreach ($this->_grantTabs() as $type => $texts) {
            if (!Authorization::can($type . '.view')) {
                continue;
            }
            $grants[] = [
                'name' => $texts[0],
                'id' => "certificate-$type",
                'generator' => function () use ($type) {
                    $this->_grantTab($type);
                }
            ];
        }
        if ($grants) {
            $tabData[] = ['tabs' => ['name' => _('Associations'), 'tabData' => $grants]];
        }
        if (Authorization::can('host.view')) {
            $tabData[] = [
                'name' => _('Results'),
                'id' => 'certificate-results',
                'generator' => function () {
                    $this->certificateResults();
                }
            ];
        }
        $this->renderEditTabs($tabData, $this->obj);
    }
    /**
     * Submit the edit function.
     *
     * @return void
     */
    public function editPost()
    {
        $this->handleEditPost(
            'Certificate',
            'CERTIFICATE_EDIT',
            _('Certificate updated!'),
            _('Certificate Update Success'),
            _('Certificate Update Fail'),
            function (&$serverFault) {
                global $tab;
                switch ($tab) {
                    case 'certificate-general':
                        $this->certificateGeneralPost();
                        break;
                    case 'certificate-host':
                        $this->_grantPost('host');
                        break;
                    case 'certificate-group':
                        $this->_grantPost('group');
                        break;
                    case 'certificate-bundle':
                        $this->_grantPost('bundle');
                        break;
                }
                if (!$this->obj->save()) {
                    $serverFault = true;
                    throw new \Exception(_('Certificate update failed!'));
                }
            }
        );
    }
}
