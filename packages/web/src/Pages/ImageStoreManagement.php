<?php
/**
 * Image Stores.
 *
 * PHP version 7.4+
 *
 * @category ImageStoreManagement
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Pages;

use FOG\Auth\Authorization;
use FOG\Base\FOGPage;
use FOG\Router\HTTPResponseCodes;
use FOG\Util\ImageStores;

/**
 * Image Stores (#4248, ADR 0076): each store, its name, and the folders of the
 * storage nodes that lead to it.
 *
 * The node is `imagestores`, plural, for the reason that BootPinManagement gives.
 * Authorization::NODE_ALIASES maps it onto `storagenode`. ImageStores has the
 * rules, and what a user can see.
 *
 * @category ImageStoreManagement
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class ImageStoreManagement extends FOGPage
{
    /**
     * The node this page answers for.
     *
     * @var string
     */
    public $node = 'imagestores';
    /**
     * Initializes the Image Stores page.
     *
     * @param string $name the name to construct with.
     */
    public function __construct($name = '')
    {
        $this->name = ('' !== trim((string)$name)) ? $name : _('Image Stores');
        parent::__construct($this->name);
    }
    /**
     * The list of the image stores.
     *
     * It is index() so render() loads fog.imagestores.list.js for the node's
     * default page.
     *
     * @param mixed ...$args unused, present for signature compatibility
     *
     * @return void
     */
    public function index(...$args)
    {
        $this->title = _('Image Stores');
        // The gate of the page asks the same. This is for a page reached some
        // other way.
        if (!Authorization::can('storagenode.view')) {
            echo $this->_box(
                _('Image Stores'),
                '<p>' . _('You do not have permission to view the image stores.') . '</p>',
                ['color' => 'warning']
            );
            return;
        }
        echo $this->_box(
            _('Image Stores'),
            '<p>'
            . _('FOG finds the image stores by itself. Storage nodes that use one folder, such as a share of a NAS, lead to one store.')
            . ' ' . _('To add a store, add a storage node or a storage pool. A store leaves this list when no storage node leads to it. Its files stay.')
            . '</p><div id="imagestores-list">' . self::_list() . '</div>'
        );
        echo Authorization::can('storagenode.edit') ? self::_renameModal() : '';
    }
    /**
     * Dispatch anchor for sub=rename. A GET never does the work.
     *
     * @return void
     */
    public function rename()
    {
        self::methodNotAllowed();
    }
    /**
     * Changes the name of one image store, its minimum of free space, or both.
     * Only a value that was posted is changed. The answer has the new list.
     *
     * @return void
     */
    public function renamePost()
    {
        self::requirePostMethod();
        static::checkAuthAndCSRF();
        header('Content-type: application/json');
        try {
            $changes = [];
            // Raw: ImageStores refuses a control character, which the clean-up
            // at boot removes.
            $name = self::rawRequestParam('name');
            if (is_string($name)) {
                $changes['name'] = $name;
            }
            if (null !== self::rawRequestParam('minfree')) {
                $changes['minFree'] = self::postedMinFree();
            }
            ImageStores::edit((int)self::rawRequestParam('id', 0), $changes);
            $body = [
                'title' => _('Image Store Update Success'),
                'msg' => _('The image store is saved.'),
                'list' => self::_list()
            ];
        } catch (\Exception $e) {
            self::sendFail($e, _('Image Store Update Fail'));
        }
        static::jsonSend(HTTPResponseCodes::HTTP_ACCEPTED, (string)json_encode($body));
    }
    /**
     * What is in the container of the page: the list and its button, or a text
     * when there is no store. HTML, and each value in it is escaped.
     *
     * @return string
     */
    private static function _list(): string
    {
        $stores = ImageStores::listing();
        if (!$stores) {
            return '<p class="mb-0">' . _('FOG has not found an image store yet. FOG looks when the FOGFileDeleter service runs.') . '</p>';
        }
        $mayEdit = Authorization::can('storagenode.edit');
        $rows = '';
        foreach ($stores as $store) {
            $minimum = self::minFreeFields($store['minFree']);
            $rows .= '<tr' . ($mayEdit ? self::dataAttributes([
                'id' => $store['id'],
                'name' => $store['named'] ? $store['name'] : '',
                'automatic' => ImageStores::automaticName($store),
                'minfree' => $minimum['minFree'],
                'unit' => $minimum['unit']
            ]) : '') . '><td class="text-break">' . \Initiator::e($store['name']) . '</td><td class="text-break">'
                . implode('<br>', array_map([self::class, '_folder'], $store['folders'])) . '</td>'
                . '<td data-order="' . $store['minFree'] . '">'
                . ($store['minFree'] < 1 ? _('None') : self::formatByteSize($store['minFree'])) . '</td></tr>';
        }
        return self::listTable('imagestores-table', [_('Name'), _('Folders'), _('Minimum free space')], $rows, $mayEdit)
            . ($mayEdit ? self::actionBox(self::makeButton(
                'imagestore-rename',
                _('Edit'),
                'btn btn-secondary float-start',
                'type="button" disabled="disabled"' . self::dataAttributes(['many' => _('Select only one row')])
            )) : '');
    }
    /**
     * One line of the Folders cell, as HTML.
     *
     * @param array $folder One of the folders of ImageStores::listing().
     *
     * @return string
     */
    private static function _folder(array $folder): string
    {
        return '<a href="../management/index.php?node=storagenode&sub=edit&id=' . $folder['nodeID'] . '">'
            . \Initiator::e($folder['nodeName']) . '</a>'
            . ($folder['nodeEnabled'] ? '' : ' <span class="badge text-bg-secondary">' . _('Disabled') . '</span>')
            . ' ' . \Initiator::e($folder['path']);
    }
    /**
     * The dialog of the Edit button. Its script fills it.
     *
     * @return string
     */
    private static function _renameModal(): string
    {
        return self::makeModal(
            'imagestore-rename-modal',
            '<h4 class="modal-title">' . _('Edit Image Store') . '</h4>',
            '<label class="form-label" for="imagestore-name">' . _('Name') . '</label>'
            . '<input type="text" class="form-control" id="imagestore-name" autocomplete="off" aria-describedby="imagestore-name-help"/>'
            . '<div class="form-text" id="imagestore-name-help">' . _('Leave it empty to use the automatic name.') . '</div>'
            . '<label class="form-label mt-3" for="imagestoreminfree">' . _('Minimum free space') . '</label>'
            . self::minFreeInput('imagestore')
            . '<div class="form-text">' . _('It counts for each storage pool of this image store.') . '</div>'
            . '<p class="text-danger text-break mt-2 mb-0" id="imagestore-refusal" role="alert"></p>',
            self::makeButton(
                'imagestore-cancel',
                _('Cancel'),
                'btn btn-outline-secondary float-start',
                'type="button" data-bs-dismiss="modal"'
            )
            . self::makeButton(
                'imagestore-save',
                _('Save'),
                'btn btn-primary float-end',
                'type="button"' . self::dataAttributes(['no-answer' => _('The server gave no answer.')])
            ),
            '',
            'primary'
        );
    }
}
