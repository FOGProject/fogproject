<?php
/**
 * Post-download and post-init script editor.
 *
 * PHP version 7.4+
 *
 * @category PostDownloadManagement
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Pages;

use FOG\Audit\Audit;
use FOG\Auth\Authorization;
use FOG\Base\FOGPage;
use FOG\Exception\ServerFault;
use FOG\Items\StorageGroup;
use FOG\Managers\StorageScriptRevisionManager;
use FOG\Router\HTTPResponseCodes;
use FOG\Util\FosScriptImport;
use FOG\Util\ShellScriptCheck;
use FOG\Exception\StorageScriptConflict;
use FOG\Util\StorageScripts;

/**
 * Post-download and post-init script editor (#2322).
 *
 * The scripts live in the script store on the FOG server (FosScriptStore),
 * not in the database and not on a share, so the page is not an ORM page: it
 * has no list, no add and no model. Each tab has a storage group picker.
 * Every request names the group, and StorageScripts::requireGroup() checks it
 * against the Storage Sync rule each time. A group whose scripts are not in
 * the store yet shows an Import from the master node button.
 *
 * A script runs as root in FOS on every host that deploys, so the permission
 * postdownload.edit equals admin (Authorization::coreRegistry()). A user with
 * postdownload.view reads the scripts and gets no way to change one.
 *
 * Every write carries the hash of the content the editor opened. The store
 * refuses the write with a conflict (HTTP 409) when the file changed since.
 *
 * @category PostDownloadManagement
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class PostDownloadManagement extends FOGPage
{
    /**
     * The node this page answers for.
     *
     * @var string
     */
    public $node = 'postdownload';
    /**
     * Initializes the editor page.
     *
     * @param string $name the name to construct with.
     */
    public function __construct($name = '')
    {
        $this->name = ('' !== trim((string)$name))
            ? $name
            : _('Post-download Scripts');
        parent::__construct($this->name);
    }
    /**
     * The tab titles, by root.
     *
     * @return array root => title
     */
    private static function _rootTitles()
    {
        return [
            'postdownload' => _('Post-download'),
            'postinit' => _('Post-init'),
        ];
    }
    /**
     * The text the editor script shows, as one JSON attribute.
     *
     * The JSON is escaped for the attribute; jQuery's data() decodes it.
     *
     * @return string
     */
    private static function _editorAttr()
    {
        $i18n = [
            'none' => _('No problems found.'),
            'errors' => _('Errors: %d'),
            'warnings' => _('Warnings: %d'),
            'previous' => _('Previous problem'),
            'next' => _('Next problem'),
            'gotoLine' => _('Go to line %d'),
            'failed' => _('The script check could not run.'),
            'discard' => _('This script has unsaved changes. Discard them?'),
            'conflict' => _(
                'This script changed on the server after you opened it. '
                . 'Load the new version and lose your changes?'
            ),
            'newPrompt' => _('Name of the new script'),
            'invalidName' => _(
                'The name must start with a letter, a digit or an '
                . 'underscore. It may hold only letters, digits, dots, '
                . 'hyphens and underscores, and 128 characters at most.'
            ),
            'confirmDelete' => _('Delete the script %s? This cannot be undone.'),
            'loadFailed' => _('The script could not be loaded.'),
            'unsaved' => _('Unsaved changes'),
            'historyEmpty' => _('No versions are stored for this script yet.'),
            'historyLoadFailed' => _('The history could not be loaded.'),
            'historyPick' => _('Select a version to compare it with the editor.'),
            'tooLarge' => _('Too large to compare.'),
            'same' => _('This version is the same as the text in the editor.'),
            'confirmRestore' => _(
                'Restore this version of %s? The script on the FOG server '
                . 'is replaced, and any unsaved changes in the editor are lost.'
            ),
            'confirmPurgeOne' => _(
                'Delete this version of %s from the history? This cannot be undone.'
            ),
            'confirmPurgeAll' => _(
                'Delete all history of %s in this storage group? This cannot be undone.'
            ),
            'actions' => [
                'baseline' => _('Before the first recorded save'),
                'save' => _('Saved'),
                'create' => _('Created'),
                'restore' => _('Restored'),
                'delete' => _('Deleted'),
            ],
        ];
        return 'data-i18n="' . \Initiator::e((string)json_encode($i18n)) . '"';
    }
    /**
     * Writes the history card of a tab. It starts hidden.
     *
     * The list of versions and the diff are filled by the page script. The
     * buttons that restore or delete a version are written only for a user
     * with postdownload.edit. The server refuses them for anyone else.
     *
     * @param bool $editable Whether the user holds postdownload.edit.
     *
     * @return void
     */
    private static function _historyCard($editable)
    {
        echo '<div class="card postdownload-history d-none mt-3">';
        echo '<div class="card-header">' . \Initiator::e(_('History'))
            . '</div>';
        echo '<div class="card-body"><div class="row">';
        echo '<div class="col-md-5 mb-3">';
        echo '<div class="list-group postdownload-revisions"></div>';
        echo '<div class="form-text postdownload-history-status"></div>';
        echo '</div>';
        echo '<div class="col-md-7">';
        echo '<pre class="postdownload-diff border rounded p-2 mb-0'
            . ' font-monospace small"></pre>';
        echo '</div>';
        echo '</div></div>';
        echo '<div class="card-footer clearfix">';
        echo self::makeButton(
            '',
            _('Close'),
            'btn btn-outline-secondary float-start postdownload-history-close',
            'type="button"'
        );
        if ($editable) {
            echo self::makeButton(
                '',
                _('Delete this version'),
                'btn btn-danger float-start postdownload-purge-one',
                'type="button" disabled'
            );
            echo self::makeButton(
                '',
                _('Delete all history'),
                'btn btn-danger float-start postdownload-purge-all',
                'type="button"'
            );
            echo self::makeButton(
                '',
                _('Restore this version'),
                'btn btn-primary float-end postdownload-restore',
                'type="button" disabled'
            );
        }
        echo '</div>';
        echo '</div>';
    }
    /**
     * Shows the editor.
     *
     * Variadic to match FOGPage::index(...$args).
     *
     * @param mixed ...$args unused, present for signature compatibility
     *
     * @return void
     */
    public function index(...$args)
    {
        $this->title = _('Post-download Scripts');
        // One picker per tab. The files shown are those of the default
        // group, checked by the same rule as every later request.
        $panes = [];
        try {
            foreach (array_keys(StorageScripts::ROOTS) as $root) {
                $picker = StorageScripts::picker($root);
                $names = [];
                foreach ($picker['allowed'] as $groupID) {
                    $names[$groupID] = (string)(new StorageGroup($groupID))
                        ->get('name');
                }
                $panes[$root] = [
                    'picker' => $picker,
                    'names' => $names,
                    'files' => [],
                    'imported' => true,
                    'node' => '',
                    'error' => ''
                ];
                try {
                    $list = self::_listFor($root, $picker['default']);
                    $panes[$root]['files'] = $list['files'];
                    $panes[$root]['imported'] = $list['imported'];
                    $panes[$root]['node'] = $list['node'];
                } catch (\Exception $e) {
                    $panes[$root]['error'] = self::errorSentence($e);
                }
            }
        } catch (\Exception $e) {
            echo '<div class="card card-body">';
            echo '<div class="alert alert-danger mb-0">';
            echo \Initiator::e(
                sprintf(
                    _('The script store is not available: %s'),
                    self::errorSentence($e)
                )
            );
            echo '</div></div>';
            return;
        }
        $editable = Authorization::can('postdownload.edit');
        $attr = self::_editorAttr();
        echo '<div class="card card-body" id="postdownload-editor">';
        echo '<p>';
        echo \Initiator::e(
            _(
                'A script is saved in the script store on the FOG server, '
                . 'for the storage group you choose. FOS fetches it from '
                . 'the FOG server on every boot, and no share holds a '
                . 'copy. A storage group that uses the central copy in '
                . 'Storage Sync is not listed. It is not editable here.'
            )
        );
        echo '</p>';
        echo '<ul class="nav nav-tabs" role="tablist">';
        $first = true;
        foreach (self::_rootTitles() as $root => $title) {
            echo '<li class="nav-item" role="presentation">';
            echo '<button type="button" class="nav-link'
                . ($first ? ' active' : '') . '" data-bs-toggle="tab"'
                . ' data-bs-target="#postdownload-pane-' . $root . '"'
                . ' role="tab">' . \Initiator::e($title) . '</button>';
            echo '</li>';
            $first = false;
        }
        echo '</ul>';
        echo '<div class="tab-content pt-3">';
        $first = true;
        foreach (self::_rootTitles() as $root => $title) {
            $entry = StorageScripts::ROOTS[$root]['entry'];
            echo '<div class="tab-pane fade' . ($first ? ' show active' : '')
                . '" id="postdownload-pane-' . $root . '" role="tabpanel"'
                . ' data-root="' . $root . '" data-entry="'
                . \Initiator::e($entry) . '" data-imported="'
                . ($panes[$root]['imported'] ? '1' : '0') . '">';
            // The storage group of this tab. The primary group is the
            // central copy and is marked.
            $pane = $panes[$root];
            echo '<div class="mb-3">';
            echo '<label class="form-label" for="postdownload-group-'
                . $root . '">' . \Initiator::e(_('Storage group'))
                . '</label>';
            echo '<select class="form-select postdownload-group"'
                . ' id="postdownload-group-' . $root . '">';
            foreach ($pane['names'] as $groupID => $groupName) {
                echo '<option value="' . (int)$groupID . '"'
                    . ($groupID === $pane['picker']['default'] ? ' selected' : '')
                    . '>' . \Initiator::e(
                        $groupID === $pane['picker']['primary']
                            ? sprintf(_('%s (central)'), $groupName)
                            : $groupName
                    ) . '</option>';
            }
            echo '</select>';
            echo '<div class="form-text postdownload-node">'
                . \Initiator::e($pane['node']) . '</div>';
            // A group whose scripts are not in the store yet: the upgrade
            // import failed for it, or it has no folders. The button runs
            // the import for the chosen group.
            if ($editable) {
                echo self::makeButton(
                    '',
                    _('Import from the master node'),
                    'btn btn-primary postdownload-import mt-2'
                        . ($pane['imported'] ? ' d-none' : ''),
                    'type="button"'
                );
            }
            echo '<div class="alert alert-danger mt-2 mb-0 postdownload-error'
                . ('' === $pane['error'] ? ' d-none' : '') . '">'
                . \Initiator::e($pane['error']) . '</div>';
            echo '</div>';
            echo '<div class="row">';
            // The file list.
            echo '<div class="col-md-3 mb-3">';
            echo '<div class="list-group postdownload-files mb-2">';
            foreach ($pane['files'] as $file) {
                echo '<a href="#" class="list-group-item list-group-item-action'
                    . ' postdownload-file" data-name="'
                    . \Initiator::e($file) . '">'
                    . \Initiator::e($file) . '</a>';
            }
            echo '</div>';
            if ($editable) {
                echo self::makeButton(
                    '',
                    _('New script'),
                    'btn btn-secondary postdownload-new',
                    'type="button"'
                );
            }
            echo '</div>';
            // The editor.
            echo '<div class="col-md-9">';
            echo '<div class="postdownload-current text-muted mb-1"></div>';
            echo '<textarea class="form-control postdownload-script"'
                . ' data-root="' . $root . '" ' . $attr
                . ($editable ? '' : ' readonly')
                . ' rows="16" spellcheck="false"></textarea>';
            echo '<div class="mt-3 clearfix">';
            if ($editable) {
                echo self::makeButton(
                    '',
                    _('Delete'),
                    'btn btn-danger float-start postdownload-delete',
                    'type="button"'
                );
                echo self::makeButton(
                    '',
                    _('Save'),
                    'btn btn-primary float-end postdownload-save',
                    'type="button"'
                );
            }
            // The history is for every viewer. It is a secondary action, so
            // it is emitted after Save and lands left of it. The editor
            // enables it when a script is open.
            echo self::makeButton(
                '',
                _('History'),
                'btn btn-secondary float-end postdownload-history-open',
                'type="button" disabled'
            );
            echo '</div>';
            self::_historyCard($editable);
            echo '</div>';
            echo '</div>';
            echo '</div>';
            $first = false;
        }
        echo '</div>';
        echo '</div>';
    }
    /**
     * Reads the posted root and name, or refuses them.
     *
     * @throws \Exception When the root or the name is not valid.
     *
     * @return array [root, name]
     */
    private static function _postedTarget()
    {
        $root = (string)filter_input(INPUT_POST, 'root');
        $name = (string)filter_input(INPUT_POST, 'name');
        if (!StorageScripts::validRoot($root) || !StorageScripts::validName($name)) {
            throw new \Exception(_('The script root or name is not valid.'));
        }
        return [$root, $name];
    }
    /**
     * The group and master node a request names, checked against the rule.
     *
     * Every read and write goes through here, so the picker is never trusted.
     *
     * @param string $root      The root.
     * @param mixed  $requested The group id from the request.
     *
     * @throws \Exception 400 or 403 for a group the rule refuses, or a
     *                    group with no usable master.
     *
     * @return array [StorageGroup, StorageScripts]
     */
    private static function _target($root, $requested)
    {
        $group = StorageScripts::requireGroup($root, $requested);
        return [$group, new StorageScripts($group)];
    }
    /**
     * The files of a root in the script store, for a group.
     *
     * @param string $root      The root.
     * @param mixed  $requested The group id.
     *
     * @throws \Exception When the group is refused.
     *
     * @return array files (names), imported (whether the group's scripts are
     *               in the store) and node (a label for the page)
     */
    private static function _listFor($root, $requested)
    {
        [$group, $scripts] = self::_target($root, $requested);
        $imported = StorageScripts::isImported((int)$group->get('id'));
        return [
            'files' => $imported ? $scripts->listFiles($root) : [],
            'imported' => $imported,
            'node' => $imported
                ? _('Script store: the FOG server')
                : _('The scripts of this storage group are not in the script store yet.')
        ];
    }
    /**
     * The HTTP status of a failure: 409 conflict, 403 refused group, 404 for
     * a missing history row, 503 for a database that could not be read, else
     * 400.
     *
     * @param \Exception $e The exception.
     *
     * @return int
     */
    private static function _failCode(\Exception $e)
    {
        if ($e instanceof StorageScriptConflict) {
            return HTTPResponseCodes::HTTP_CONFLICT;
        }
        // The server is at fault, so not the 400 of a refusal (#4640).
        if ($e instanceof ServerFault) {
            return HTTPResponseCodes::HTTP_INTERNAL_SERVER_ERROR;
        }
        if (HTTPResponseCodes::HTTP_SERVICE_UNAVAILABLE === $e->getCode()) {
            return HTTPResponseCodes::HTTP_SERVICE_UNAVAILABLE;
        }
        // A history row that does not exist (getrevision, restorescript,
        // purgehistory).
        if (HTTPResponseCodes::HTTP_NOT_FOUND === $e->getCode()) {
            return HTTPResponseCodes::HTTP_NOT_FOUND;
        }
        return HTTPResponseCodes::HTTP_FORBIDDEN === $e->getCode()
            ? HTTPResponseCodes::HTTP_FORBIDDEN
            : HTTPResponseCodes::HTTP_BAD_REQUEST;
    }
    /**
     * The first twelve characters of a hash, for the audit detail.
     *
     * @param string $hash The hash.
     *
     * @return string
     */
    private static function _short($hash)
    {
        return substr((string)$hash, 0, 12);
    }
    /**
     * Stores one revision of a script, after its write succeeded.
     *
     * The write to the node is done, so a failure here must not turn the
     * save into an error. It returns false, and the caller names it in the
     * audit detail.
     *
     * @param string       $root    The root.
     * @param string       $name    The script.
     * @param StorageGroup $group   The group written.
     * @param string       $action  baseline, save, create, restore or delete.
     * @param string       $content The stored text, '' for a delete.
     * @param string       $hash    Its hash, '' for a delete.
     *
     * @return bool Whether the row was stored.
     */
    private static function _record($root, $name, $group, $action, $content, $hash)
    {
        try {
            return (new StorageScriptRevisionManager())->record(
                $root,
                $name,
                (int)$group->get('id'),
                $action,
                $content,
                $hash
            );
        } catch (\Throwable $e) {
            return false;
        }
    }
    /**
     * The audit detail ending of a write whose revision was not stored.
     *
     * @param bool $stored Whether every revision of the write was stored.
     *
     * @return string
     */
    private static function _historyNote($stored)
    {
        return $stored ? '' : '; history not recorded';
    }
    /**
     * A stored time as the viewer reads it.
     *
     * @param string $time The datetime of the storage zone.
     *
     * @return string
     */
    private static function _displayTime($time)
    {
        try {
            return self::toDisplay((string)$time)->format(self::displayFormat('datetime'));
        } catch (\Throwable $e) {
            // One time that does not parse must not hide the whole history.
            return (string)$time;
        }
    }
    /**
     * The revision a request names, and the group it was read for.
     *
     * The row is found by id, so its root and group are the row's own. The
     * request's group must pass the editor's rule for the row's root, and
     * must be the group the row was written in. So a user cannot read, or
     * restore, or delete a version of a group the picker refuses, and
     * cannot reach the version of one group through another.
     *
     * @param mixed $id        The posted or queried id.
     * @param mixed $requested The posted or queried group id.
     *
     * @throws \Exception 400, 403 or 404, with a message for the user.
     *
     * @return array The row of StorageScriptRevisionManager::one() and the
     *               StorageGroup.
     */
    private static function _revisionFor($id, $requested)
    {
        $raw = trim((string)$id);
        if ('' === $raw || !ctype_digit($raw) || (int)$raw < 1) {
            throw new \Exception(
                _('Choose a version.'),
                HTTPResponseCodes::HTTP_BAD_REQUEST
            );
        }
        $row = (new StorageScriptRevisionManager())->one((int)$raw);
        if (null === $row) {
            throw new \Exception(
                _('That version does not exist.'),
                HTTPResponseCodes::HTTP_NOT_FOUND
            );
        }
        $group = StorageScripts::requireGroup((string)$row['ssrRoot'], $requested);
        if ((int)$row['ssrStorageGroupID'] !== (int)$group->get('id')) {
            throw new \Exception(
                _('That version belongs to another storage group.'),
                HTTPResponseCodes::HTTP_FORBIDDEN
            );
        }
        return [$row, $group];
    }
    /**
     * Sends the answer of a write, and records its outcome.
     *
     * The page gate (Authorization::requirePagePermission()) has written the
     * header row of this request already. This only names the script on it
     * and sets the outcome, so the request has one audit row.
     *
     * @param string      $root   The root.
     * @param string      $name   The script.
     * @param string      $detail Machine detail for the audit row.
     * @param string      $msg    The message the page shows.
     * @param string      $title  The title the page shows.
     * @param string|null $hash   The new hash, or null for none.
     *
     * @return void
     */
    private static function _sendDone($root, $name, $detail, $msg, $title, $hash)
    {
        Audit::identify('storagescript', 0, "$root/$name");
        Audit::markOutcome(Audit::ALLOWED, $detail);
        $body = ['msg' => $msg, 'title' => $title];
        if (null !== $hash) {
            $body['hash'] = $hash;
        }
        self::jsonSend(
            HTTPResponseCodes::HTTP_ACCEPTED,
            (string)json_encode($body)
        );
    }
    /**
     * Sends the answer of a refused or failed write.
     *
     * @param \Exception $e     The exception.
     * @param string     $title The title the page shows.
     *
     * @return void
     */
    private static function _sendFail(\Exception $e, $title)
    {
        $code = self::_failCode($e);
        self::sendFail(
            $e,
            $title,
            $code,
            HTTPResponseCodes::HTTP_FORBIDDEN === $code
                ? Audit::DENIED
                : Audit::FAILED
        );
    }
    /**
     * Answers one script as JSON: root, name, content, hash, entry, editable.
     *
     * The permission is postdownload.view (the get prefix).
     *
     * @return void
     */
    public function getfile()
    {
        header('Content-type: application/json');
        $root = (string)filter_input(INPUT_GET, 'root');
        $name = (string)filter_input(INPUT_GET, 'name');
        if (!StorageScripts::validRoot($root) || !StorageScripts::validName($name)) {
            self::jsonSend(
                HTTPResponseCodes::HTTP_BAD_REQUEST,
                (string)json_encode(
                    [
                        'error' => _('The script root or name is not valid.'),
                        'title' => _('Script Load Fail')
                    ]
                )
            );
        }
        try {
            [, $scripts] = self::_target(
                $root,
                filter_input(INPUT_GET, 'group')
            );
            $file = $scripts->read($root, $name);
        } catch (\Exception $e) {
            self::jsonSend(
                self::_failCode($e),
                (string)json_encode(
                    ['error' => $e->getMessage(), 'title' => _('Script Load Fail')]
                )
            );
        }
        self::jsonSend(
            HTTPResponseCodes::HTTP_OK,
            (string)json_encode(
                [
                    'root' => $root,
                    'name' => $name,
                    'content' => $file['content'],
                    'hash' => $file['hash'],
                    'entry' => StorageScripts::ROOTS[$root]['entry'] === $name,
                    'editable' => Authorization::can('postdownload.edit'),
                ]
            )
        );
    }
    /**
     * Answers the files of a root on the master of the chosen group.
     *
     * The permission is postdownload.view (the get prefix). The group is
     * checked against the picker rule, as on every request.
     *
     * @return void
     */
    public function getfilelist()
    {
        header('Content-type: application/json');
        $root = (string)filter_input(INPUT_GET, 'root');
        try {
            if (!StorageScripts::validRoot($root)) {
                throw new \Exception(_('The script root or name is not valid.'));
            }
            $list = self::_listFor($root, filter_input(INPUT_GET, 'group'));
        } catch (\Exception $e) {
            self::jsonSend(
                self::_failCode($e),
                (string)json_encode(
                    ['error' => $e->getMessage(), 'title' => _('Script Load Fail')]
                )
            );
        }
        self::jsonSend(
            HTTPResponseCodes::HTTP_OK,
            (string)json_encode(
                [
                    'root' => $root,
                    'files' => $list['files'],
                    'imported' => $list['imported'],
                    'node' => $list['node']
                ]
            )
        );
    }
    /**
     * Imports the scripts of a group from its master node. POST only.
     *
     * @return void
     */
    public function pullfrommaster()
    {
        self::methodNotAllowed();
    }
    /**
     * Runs the script import for the posted group (FosScriptImport).
     *
     * The sub name does not start with import, which Authorization maps to a
     * create permission this page does not register. A POST resolves to
     * postdownload.edit. The group passes the picker rule first. A group
     * that is already in the store is refused. A failed import leaves the
     * group not imported and says why.
     *
     * @return void
     */
    public function pullfrommasterPost()
    {
        self::checkAuthAndCSRF();
        header('Content-type: application/json');
        try {
            $root = (string)filter_input(INPUT_POST, 'root');
            if (!StorageScripts::validRoot($root)) {
                throw new \Exception(_('The script root or name is not valid.'));
            }
            $group = StorageScripts::requireGroup(
                $root,
                filter_input(INPUT_POST, 'group')
            );
            $groupID = (int)$group->get('id');
            if (StorageScripts::isImported($groupID)) {
                throw new \Exception(
                    _('The scripts of this storage group are already in the script store.')
                );
            }
            $result = FosScriptImport::importOne($groupID);
            if (!$result['ok']) {
                throw new \Exception(
                    sprintf(
                        _('The import failed: %s.'),
                        (string)$result['reason']
                    )
                );
            }
            self::_sendDone(
                $root,
                '(import)',
                sprintf(
                    'scripts of group %s imported from its master node',
                    (string)$group->get('name')
                ),
                _('The scripts were imported.'),
                _('Script Import Success'),
                null
            );
        } catch (\Exception $e) {
            self::_sendFail($e, _('Script Import Fail'));
        }
    }
    /**
     * Checks the script as it is typed. POST only.
     *
     * The dispatcher resolves the sub to a bare method before it adds the
     * Post suffix, so this method has to exist. The permission is
     * postdownload.view (Authorization::SUB_OVERRIDES).
     *
     * @return void
     */
    public function checkscript()
    {
        self::methodNotAllowed();
    }
    /**
     * Answers the errors and warnings of the posted script. Writes nothing.
     *
     * The content is not trimmed, so the line numbers match the lines on
     * screen.
     *
     * @return void
     */
    public function checkscriptPost()
    {
        self::checkAuthAndCSRF();
        header('Content-type: application/json');
        $content = (string)filter_input(INPUT_POST, 'content');
        if (strlen($content) > StorageScripts::MAX_BYTES) {
            self::jsonSend(
                HTTPResponseCodes::HTTP_BAD_REQUEST,
                (string)json_encode(
                    ['error' => _('That file is too large to check here.')]
                )
            );
        }
        self::jsonSend(
            HTTPResponseCodes::HTTP_OK,
            (string)json_encode(
                ShellScriptCheck::check(StorageScripts::normalize($content))
            )
        );
    }
    /**
     * Saves a script. POST only.
     *
     * @return void
     */
    public function save()
    {
        self::methodNotAllowed();
    }
    /**
     * Writes the posted content when the posted hash still matches.
     *
     * The content is read with filter_input() and not trimmed, so the script
     * is stored byte for byte.
     *
     * @return void
     */
    public function savePost()
    {
        self::checkAuthAndCSRF();
        header('Content-type: application/json');
        $root = '';
        $name = '';
        try {
            [$root, $name] = self::_postedTarget();
            $content = (string)filter_input(INPUT_POST, 'content');
            $old = (string)filter_input(INPUT_POST, 'hash');
            // One lookup, so the audit names the group written.
            [$group, $scripts] = self::_target(
                $root,
                filter_input(INPUT_POST, 'group')
            );
            // A script with no revision yet is kept as it is on disk now,
            // so the first save after the upgrade can be undone. The row is
            // stored after the write, so a refused save leaves no row.
            $baseline = null;
            $stored = true;
            if (!(new StorageScriptRevisionManager())->hasAny(
                $root,
                $name,
                (int)$group->get('id')
            )) {
                try {
                    $baseline = $scripts->read($root, $name);
                } catch (\Exception $e) {
                    // write() decides whether the save goes on. If it does,
                    // the audit row says that this version is in no history.
                    $stored = false;
                }
            }
            $new = $scripts->write($root, $name, $content, $old);
            if (null !== $baseline) {
                $stored = self::_record(
                    $root,
                    $name,
                    $group,
                    'baseline',
                    $baseline['content'],
                    $baseline['hash']
                );
            }
            $stored = self::_record(
                $root,
                $name,
                $group,
                'save',
                StorageScripts::normalize($content),
                $new
            ) && $stored;
            self::_sendDone(
                $root,
                $name,
                sprintf(
                    '%s: sha256 %s -> %s in group %s%s',
                    $name,
                    self::_short($old),
                    self::_short($new),
                    (string)$group->get('name'),
                    self::_historyNote($stored)
                ),
                _('Script saved!'),
                _('Script Save Success'),
                $new
            );
        } catch (\Exception $e) {
            self::_sendFail($e, _('Script Save Fail'));
        }
    }
    /**
     * Creates a script. POST only.
     *
     * @return void
     */
    public function newscript()
    {
        self::methodNotAllowed();
    }
    /**
     * Creates the posted script with a shell header. Refuses an existing name.
     *
     * @return void
     */
    public function newscriptPost()
    {
        self::checkAuthAndCSRF();
        header('Content-type: application/json');
        try {
            [$root, $name] = self::_postedTarget();
            [$group, $scripts] = self::_target(
                $root,
                filter_input(INPUT_POST, 'group')
            );
            $header = "#!/bin/bash\n";
            $new = $scripts->write(
                $root,
                $name,
                $header,
                null
            );
            $stored = self::_record($root, $name, $group, 'create', $header, $new);
            self::_sendDone(
                $root,
                $name,
                sprintf(
                    '%s: created, sha256 %s in group %s%s',
                    $name,
                    self::_short($new),
                    (string)$group->get('name'),
                    self::_historyNote($stored)
                ),
                _('Script created!'),
                _('Script Create Success'),
                $new
            );
        } catch (\Exception $e) {
            self::_sendFail($e, _('Script Create Fail'));
        }
    }
    /**
     * Removes a script. POST only.
     *
     * @return void
     */
    public function removescript()
    {
        self::methodNotAllowed();
    }
    /**
     * Removes the posted script when the posted hash still matches.
     *
     * @return void
     */
    public function removescriptPost()
    {
        self::checkAuthAndCSRF();
        header('Content-type: application/json');
        try {
            [$root, $name] = self::_postedTarget();
            $old = (string)filter_input(INPUT_POST, 'hash');
            [$group, $scripts] = self::_target(
                $root,
                filter_input(INPUT_POST, 'group')
            );
            $scripts->delete($root, $name, $old);
            // No content and no hash: the version before it is the last one
            // that can be restored.
            $stored = self::_record($root, $name, $group, 'delete', '', '');
            self::_sendDone(
                $root,
                $name,
                sprintf(
                    '%s: sha256 %s -> deleted in group %s%s',
                    $name,
                    self::_short($old),
                    (string)$group->get('name'),
                    self::_historyNote($stored)
                ),
                _('Script deleted!'),
                _('Script Delete Success'),
                null
            );
        } catch (\Exception $e) {
            self::_sendFail($e, _('Script Delete Fail'));
        }
    }
    /**
     * Answers the history of one script in one group, newest first.
     *
     * The permission is postdownload.view (the get prefix). The group is
     * checked against the picker rule, and only the rows of that root, name
     * and group are listed. The list holds no content.
     *
     * @return void
     */
    public function gethistory()
    {
        header('Content-type: application/json');
        $root = (string)filter_input(INPUT_GET, 'root');
        $name = (string)filter_input(INPUT_GET, 'name');
        try {
            if (!StorageScripts::validRoot($root) || !StorageScripts::validName($name)) {
                throw new \Exception(_('The script root or name is not valid.'));
            }
            $group = StorageScripts::requireGroup(
                $root,
                filter_input(INPUT_GET, 'group')
            );
            $rows = (new StorageScriptRevisionManager())->history(
                $root,
                $name,
                (int)$group->get('id')
            );
        } catch (\Exception $e) {
            self::jsonSend(
                self::_failCode($e),
                (string)json_encode(
                    ['error' => $e->getMessage(), 'title' => _('History Load Fail')]
                )
            );
        }
        $out = [];
        foreach ($rows as $row) {
            $out[] = [
                'id' => (int)$row['ssrID'],
                'action' => (string)$row['ssrAction'],
                'hash' => self::_short($row['ssrHash']),
                'user' => (string)$row['ssrCreatedBy'],
                'time' => self::_displayTime($row['ssrCreatedTime'])
            ];
        }
        self::jsonSend(
            HTTPResponseCodes::HTTP_OK,
            (string)json_encode(['revisions' => $out])
        );
    }
    /**
     * Answers one stored version with its content.
     *
     * The permission is postdownload.view (the get prefix). The row's root
     * must pass the picker rule for the requested group, and the row must
     * have been written in that group.
     *
     * @return void
     */
    public function getrevision()
    {
        header('Content-type: application/json');
        try {
            [$row] = self::_revisionFor(
                filter_input(INPUT_GET, 'id'),
                filter_input(INPUT_GET, 'group')
            );
        } catch (\Exception $e) {
            self::jsonSend(
                self::_failCode($e),
                (string)json_encode(
                    ['error' => $e->getMessage(), 'title' => _('History Load Fail')]
                )
            );
        }
        self::jsonSend(
            HTTPResponseCodes::HTTP_OK,
            (string)json_encode(
                [
                    'id' => (int)$row['ssrID'],
                    'root' => (string)$row['ssrRoot'],
                    'name' => (string)$row['ssrName'],
                    'action' => (string)$row['ssrAction'],
                    'content' => (string)$row['ssrContent'],
                    'hash' => (string)$row['ssrHash'],
                    'user' => (string)$row['ssrCreatedBy'],
                    'time' => self::_displayTime($row['ssrCreatedTime'])
                ]
            )
        );
    }
    /**
     * Restores a stored version. POST only.
     *
     * @return void
     */
    public function restorescript()
    {
        self::methodNotAllowed();
    }
    /**
     * Writes a stored version back, when the posted hash still matches.
     *
     * It is the same hash-locked write as a save, so a file that changed on
     * the node since the editor opened it is refused with 409. The restore
     * is a revision of its own (action restore). A delete version holds no
     * content and is refused. A stored copy whose hash no longer matches its
     * content is refused too: a script must never be written from a damaged
     * copy, whatever damaged it (the column holds the bytes as written).
     *
     * @return void
     */
    public function restorescriptPost()
    {
        self::checkAuthAndCSRF();
        header('Content-type: application/json');
        try {
            [$row, $group] = self::_revisionFor(
                filter_input(INPUT_POST, 'id'),
                filter_input(INPUT_POST, 'group')
            );
            $root = (string)$row['ssrRoot'];
            $name = (string)$row['ssrName'];
            if ('delete' === $row['ssrAction'] || '' === (string)$row['ssrHash']) {
                throw new \Exception(
                    _('A deleted version has no content to restore.'),
                    HTTPResponseCodes::HTTP_BAD_REQUEST
                );
            }
            $content = (string)$row['ssrContent'];
            if (!hash_equals((string)$row['ssrHash'], StorageScripts::hash($content))) {
                throw new \Exception(
                    _('The stored copy of this version is damaged. It cannot be restored.'),
                    HTTPResponseCodes::HTTP_BAD_REQUEST
                );
            }
            $old = (string)filter_input(INPUT_POST, 'hash');
            $new = (new StorageScripts($group))->write($root, $name, $content, $old);
            // write() stores the normalized text and returns its hash, so the
            // restore row holds those same bytes. The raw copy (a CRLF
            // baseline, say) would not match $new and could never be
            // restored again.
            $stored = self::_record(
                $root,
                $name,
                $group,
                'restore',
                StorageScripts::normalize($content),
                $new
            );
            self::_sendDone(
                $root,
                $name,
                sprintf(
                    '%s: sha256 %s -> %s restored from revision %d in group %s%s',
                    $name,
                    self::_short($old),
                    self::_short($new),
                    (int)$row['ssrID'],
                    (string)$group->get('name'),
                    self::_historyNote($stored)
                ),
                _('Script restored!'),
                _('Script Restore Success'),
                $new
            );
        } catch (\Exception $e) {
            self::_sendFail($e, _('Script Restore Fail'));
        }
    }
    /**
     * Deletes stored versions. POST only.
     *
     * @return void
     */
    public function purgehistory()
    {
        self::methodNotAllowed();
    }
    /**
     * Deletes one stored version, or all of one script's in one group.
     *
     * The history keeps a full copy of every version, so deleting is the
     * only way to remove a secret that was once in a script. The audit row is
     * written FIRST, and the delete is refused when that row is not stored
     * (ADR 0021 Decision 10, as Retention does). The row names the revision
     * ids and their short hashes, never content. The delete is cut to the
     * highest id the row names, so a version saved after the row was written
     * is never removed unrecorded.
     *
     * One version: POST id and group. All of a script's: POST root, name,
     * group and all=1.
     *
     * @return void
     */
    public function purgehistoryPost()
    {
        self::checkAuthAndCSRF();
        header('Content-type: application/json');
        $title = _('History Delete Fail');
        try {
            $id = filter_input(INPUT_POST, 'id');
            $revisions = new StorageScriptRevisionManager();
            if (null !== $id && false !== $id && '' !== trim((string)$id)) {
                [$row, $group] = self::_revisionFor(
                    $id,
                    filter_input(INPUT_POST, 'group')
                );
                $root = (string)$row['ssrRoot'];
                $name = (string)$row['ssrName'];
                $only = (int)$row['ssrID'];
            } elseif ('1' === (string)filter_input(INPUT_POST, 'all')) {
                [$root, $name] = self::_postedTarget();
                $group = StorageScripts::requireGroup(
                    $root,
                    filter_input(INPUT_POST, 'group')
                );
                $only = null;
            } else {
                throw new \Exception(
                    _('Choose a version, or all versions.'),
                    HTTPResponseCodes::HTTP_BAD_REQUEST
                );
            }
            $gid = (int)$group->get('id');
            $targets = $revisions->purgeTargets($root, $name, $gid, $only);
            if (count($targets) < 1) {
                throw new \Exception(
                    _('There is no history to delete.'),
                    HTTPResponseCodes::HTTP_NOT_FOUND
                );
            }
            $list = [];
            foreach ($targets as $target) {
                $list[] = (int)$target['ssrID'] . ':' . ('' === (string)$target['ssrHash']
                    ? 'none'
                    : self::_short($target['ssrHash']));
            }
            $detail = sprintf(
                '%s: deleted history revisions %s in group %s',
                $name,
                implode(',', $list),
                (string)$group->get('name')
            );
            // Audited first. No row, no delete.
            $audit = Audit::record(
                [
                    'type' => 'storagescript.history.purge',
                    'subjectType' => 'storagescript',
                    'subjectLabel' => "$root/$name",
                    'permission' => 'postdownload.edit',
                    'affectedCount' => count($targets),
                    'text' => $detail
                ]
            );
            if (!$audit) {
                throw new \Exception(
                    _('The history was not deleted, because the audit record could not be written.')
                );
            }
            $maxId = (int)end($targets)['ssrID'];
            if (!$revisions->purge($root, $name, $gid, $maxId, $only)) {
                // The DELETE was refused. The log gets the cause (#4640).
                throw self::pageWriteFault(
                    self::statementRefused(),
                    _('The history could not be deleted.'),
                    'history purge'
                );
            }
            self::jsonSend(
                HTTPResponseCodes::HTTP_ACCEPTED,
                (string)json_encode(
                    [
                        'msg' => _('History deleted!'),
                        'title' => _('History Delete Success'),
                        'count' => count($targets)
                    ]
                )
            );
        } catch (\Exception $e) {
            self::_sendFail($e, $title);
        }
    }
}
