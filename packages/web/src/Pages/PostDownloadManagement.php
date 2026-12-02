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
use FOG\Items\StorageGroup;
use FOG\Router\HTTPResponseCodes;
use FOG\Util\ShellScriptCheck;
use FOG\Exception\StorageScriptConflict;
use FOG\Util\StorageScripts;

/**
 * Post-download and post-init script editor (#2322).
 *
 * The scripts live on the master node of a storage group, not in the
 * database, so the page is not an ORM page: it has no list, no add and no
 * model. Each tab has a storage group picker. Every request names the group,
 * and StorageScripts::requireGroup() checks it against the Storage Sync rule
 * each time. The sync replicator copies the files to the other nodes.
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
        ];
        return 'data-i18n="' . \Initiator::e((string)json_encode($i18n)) . '"';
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
                    'node' => '',
                    'error' => ''
                ];
                try {
                    $list = self::_listFor($root, $picker['default']);
                    $panes[$root]['files'] = $list['files'];
                    $panes[$root]['node'] = $list['node'];
                } catch (\Exception $e) {
                    $panes[$root]['error'] = $e->getMessage();
                }
            }
        } catch (\Exception $e) {
            echo '<div class="card card-body">';
            echo '<div class="alert alert-danger mb-0">';
            echo \Initiator::e(
                sprintf(
                    _('The script store is not available: %s'),
                    $e->getMessage()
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
                'A script is saved on the master node of the storage group '
                . 'you choose. That master copies it to the other nodes of '
                . 'its group. A storage group that receives the central '
                . 'copy in Storage Sync is not listed. It is not editable '
                . 'here.'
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
                . \Initiator::e($entry) . '">';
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
            if ($editable) {
                echo '<div class="mt-3 clearfix">';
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
                echo '</div>';
            }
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
     * @return array [StorageGroup, StorageNode]
     */
    private static function _target($root, $requested)
    {
        $group = StorageScripts::requireGroup($root, $requested);
        return [$group, StorageScripts::sourceNode($group)];
    }
    /**
     * The files of a root on the master of a group.
     *
     * @param string $root      The root.
     * @param mixed  $requested The group id.
     *
     * @throws \Exception When the group is refused or the node fails.
     *
     * @return array files (names) and node (a label for the page)
     */
    private static function _listFor($root, $requested)
    {
        [, $node] = self::_target($root, $requested);
        return [
            'files' => (new StorageScripts($node))->listFiles($root),
            'node' => sprintf(
                _('Master node: %s (%s)'),
                (string)$node->get('name'),
                (string)$node->get('ip')
            )
        ];
    }
    /**
     * The HTTP status of a failure: 409 conflict, 403 refused group, else 400.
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
        Audit::markOutcome(
            HTTPResponseCodes::HTTP_FORBIDDEN === $code
                ? Audit::DENIED
                : Audit::FAILED,
            $e->getMessage()
        );
        self::jsonSend(
            $code,
            (string)json_encode(
                ['error' => $e->getMessage(), 'title' => $title]
            )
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
            [, $node] = self::_target(
                $root,
                filter_input(INPUT_GET, 'group')
            );
            $file = (new StorageScripts($node))->read($root, $name);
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
                    'node' => $list['node']
                ]
            )
        );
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
            // One lookup, so the audit names the group and node written.
            [$group, $node] = self::_target(
                $root,
                filter_input(INPUT_POST, 'group')
            );
            $new = (new StorageScripts($node))->write($root, $name, $content, $old);
            self::_sendDone(
                $root,
                $name,
                sprintf(
                    '%s: sha256 %s -> %s in group %s on %s',
                    $name,
                    self::_short($old),
                    self::_short($new),
                    (string)$group->get('name'),
                    (string)$node->get('name')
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
            [$group, $node] = self::_target(
                $root,
                filter_input(INPUT_POST, 'group')
            );
            $new = (new StorageScripts($node))->write(
                $root,
                $name,
                "#!/bin/bash\n",
                null
            );
            self::_sendDone(
                $root,
                $name,
                sprintf(
                    '%s: created, sha256 %s in group %s on %s',
                    $name,
                    self::_short($new),
                    (string)$group->get('name'),
                    (string)$node->get('name')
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
            [$group, $node] = self::_target(
                $root,
                filter_input(INPUT_POST, 'group')
            );
            (new StorageScripts($node))->delete($root, $name, $old);
            self::_sendDone(
                $root,
                $name,
                sprintf(
                    '%s: sha256 %s -> deleted in group %s on %s',
                    $name,
                    self::_short($old),
                    (string)$group->get('name'),
                    (string)$node->get('name')
                ),
                _('Script deleted!'),
                _('Script Delete Success'),
                null
            );
        } catch (\Exception $e) {
            self::_sendFail($e, _('Script Delete Fail'));
        }
    }
}
