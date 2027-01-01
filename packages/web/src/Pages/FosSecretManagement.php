<?php
/**
 * The FOS secret store page.
 *
 * PHP version 7.4+
 *
 * @category FosSecretManagement
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Pages;

use FOG\Audit\Audit;
use FOG\Auth\Authorization;
use FOG\Base\FOGPage;
use FOG\Exception\DuplicateKey;
use FOG\Items\FosSecret;
use FOG\Managers\FosSecretManager;
use FOG\Router\HTTPResponseCodes;

/**
 * The FOS secret store page (#2607).
 *
 * An administrator saves named secrets here. A post-init or post-download
 * script reads one as $FOGSECRET_<NAME>. service/fossecrets.php sends the
 * values to a boot that holds its task's token.
 *
 * A value is WRITE-ONLY. The page lists the names, who changed each and
 * when. No page, no JSON answer and no export returns a value, and an edit
 * form never holds one: Replace value takes a new one. The class is not a
 * REST class, so the API has no route for it either.
 *
 * Because the node's name maps to an ORM class, FOGPage has generic subs
 * (export, import, delete) that would reach the table. This page declares
 * each of them and refuses it, so a request to one of them never reads or
 * writes a row.
 *
 * Permissions are the registry node `fossecret`: view lists the names,
 * create adds a name, edit replaces a value, delete removes a name. They map
 * from the sub by the naming convention (Authorization::_subToAction()).
 *
 * @category FosSecretManagement
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class FosSecretManagement extends FOGPage
{
    /**
     * The node this page answers for.
     *
     * @var string
     */
    public $node = 'fossecret';
    /**
     * Where the list script posts "Delete selected".
     *
     * @var string
     */
    public $deleteSub = 'deletesecret';
    /**
     * Initializes the page.
     */
    public function __construct()
    {
        $this->name = _('FOS Secrets');
        parent::__construct($this->name);
    }
    /**
     * Presents the secret names and the form that saves one.
     *
     * @param mixed ...$args unused, present for signature compatibility
     *
     * @return void
     */
    public function index(...$args)
    {
        $this->title = _('FOS Secrets');
        $this->headerData = [
            _('Name'),
            _('Variable in a script'),
            _('Changed by'),
            _('Changed on')
        ];
        $this->attributes = [[], [], [], []];
        $labelClass = 'col-sm-3 col-form-label';
        $fields = [
            self::makeLabel(
                $labelClass,
                'fossecret-name',
                _('Secret name')
            ) => self::makeInput(
                'form-control',
                'name',
                'SMB_PASS',
                'text',
                'fossecret-name',
                '',
                false,
                false,
                -1,
                64,
                'spellcheck="false"'
            ),
            self::makeLabel(
                $labelClass,
                'fossecret-value',
                _('Secret value')
            ) => self::makeInput(
                'form-control',
                'value',
                _('The value is never shown again'),
                'password',
                'fossecret-value',
                '',
                false,
                false,
                -1,
                FosSecret::MAX_BYTES,
                'spellcheck="false"'
            )
        ];
        // Add secret posts to sub=addsecret, Replace value to sub=editsecret.
        $addButtons = '';
        if (Authorization::can(
            Authorization::resolvePagePermission($this->node, 'addsecret', true)
        )) {
            $addButtons .= self::makeButton(
                'fossecret-add',
                _('Add secret'),
                'btn btn-primary float-end'
            );
        }
        if (Authorization::can(
            Authorization::resolvePagePermission($this->node, 'editsecret', true)
        )) {
            $addButtons .= self::makeButton(
                'fossecret-replace',
                _('Replace value'),
                'btn btn-secondary float-end'
            );
        }
        // With no allowed source the endpoint sends nothing, so say so.
        if ('' === trim((string)self::getSetting('FOG_HOSTKEY_ALLOWED_SOURCES'))) {
            echo '<div class="alert alert-warning" role="alert" '
                . 'id="fossecret-no-sources">'
                . sprintf(
                    _(
                        'FOS receives no secrets until FOG Settings > %s '
                        . 'lists your imaging networks. Until then every '
                        . 'script sees each $FOGSECRET_ variable empty.'
                    ),
                    // The link opens FOG Settings filtered to the setting
                    // it names.
                    '<a href="?node=about&sub=settings&search=FOG_HOSTKEY_ALLOWED_SOURCES"><b>'
                    . 'FOG_HOSTKEY_ALLOWED_SOURCES</b></a>'
                )
                . '</div>';
        }
        // A user who can do neither gets no form.
        if ('' !== $addButtons) {
            echo '<div class="card card-primary card-outline">';
            echo '<div class="card-header">';
            echo '<h4 class="card-title">' . _('Save a secret') . '</h4>';
            echo '</div>';
            echo '<div class="card-body" id="fossecret-form">';
            echo '<p>'
                . \Initiator::e(
                    _(
                        'A script names a secret as $FOGSECRET_ followed by the '
                        . 'secret name. FOS gets the value only for a task that '
                        . 'runs with its task token, and only when '
                        . 'FOG_HOSTKEY_ALLOWED_SOURCES is set and the FOS '
                        . 'machine is inside it. A boot with no task gets no '
                        . 'secret. A name starts with a capital letter and holds '
                        . 'only capital letters, digits and underscores, up to '
                        . '64 characters.'
                    )
                )
                . '</p>';
            echo self::formFields($fields);
            echo '</div>';
            echo '<div class="card-footer">' . $addButtons . '</div>';
            echo '</div>';
        }
        echo self::makeFormTag(
            '',
            'fossecret-list-form',
            $this->formAction,
            'post',
            'application/x-www-form-urlencoded',
            true
        );
        echo '<div class="card card-primary card-outline">';
        echo '<div class="card-header">';
        echo '<h4 class="card-title">' . _('Stored secrets') . '</h4>';
        echo '</div>';
        echo '<div class="card-body">';
        $this->render(
            12,
            'dataTable',
            '',
            'display table table-bordered table-striped',
            false
        );
        echo '</div>';
        echo '</div>';
        echo '</form>';
    }
    /**
     * Serves the names as one JSON list. No value is in it.
     *
     * @return void
     */
    public function getSecretList()
    {
        header('Content-type: application/json');
        $data = [];
        foreach (FosSecretManager::listing() as $row) {
            $data[] = [
                'name' => $row['name'],
                'variable' => '$FOGSECRET_' . $row['name'],
                'user' => $row['user'],
                'date' => $row['date'],
                // Painted over the cell by fog.common.js: the viewer's zone
                // and date and time format (#3154).
                'date__display' => self::validDate($row['date'])
                    ? self::formatTime($row['date'], self::displayFormat('datetime'))
                    : ''
            ];
        }
        self::jsonSend(
            HTTPResponseCodes::HTTP_SUCCESS,
            (string)json_encode(['data' => $data])
        );
    }
    /**
     * Dispatch anchor for sub=addsecret. A GET never does the work.
     *
     * @return void
     */
    public function addsecret()
    {
        self::methodNotAllowed();
    }
    /**
     * Adds a secret. Refuses a name that exists.
     *
     * @return void
     */
    public function addsecretPost()
    {
        $this->_write(true);
    }
    /**
     * Dispatch anchor for sub=editsecret. A GET never does the work.
     *
     * @return void
     */
    public function editsecret()
    {
        self::methodNotAllowed();
    }
    /**
     * Replaces the value of a secret. Refuses a name that does not exist.
     *
     * @return void
     */
    public function editsecretPost()
    {
        $this->_write(false);
    }
    /**
     * Dispatch anchor for sub=deletesecret. A GET never does the work.
     *
     * @return void
     */
    public function deletesecret()
    {
        self::methodNotAllowed();
    }
    /**
     * Deletes the selected secrets by name.
     *
     * @return void
     */
    public function deletesecretPost()
    {
        self::checkAuthAndCSRF();
        header('Content-type: application/json');
        try {
            // The standard confirm modal ($.deleteSelected) posts
            // confirmdel=1 after the user confirms, and the ids as remitems.
            // The row id of the grid is the secret name.
            if (1 !== (int)filter_input(INPUT_POST, 'confirmdel')) {
                throw new \Exception(_('The delete was not confirmed'), 400);
            }
            $names = filter_input(
                INPUT_POST,
                'remitems',
                FILTER_DEFAULT,
                FILTER_REQUIRE_ARRAY
            );
            if (!is_array($names) || [] === $names) {
                throw new \Exception(_('No secret was selected'), 400);
            }
            $done = [];
            foreach ($names as $name) {
                $id = FosSecretManager::idByName((string)$name);
                if ($id < 1) {
                    continue;
                }
                $Secret = new FosSecret($id);
                if ($Secret->isValid() && $Secret->destroy()) {
                    $done[] = (string)$name;
                }
            }
            if ([] === $done) {
                throw new \Exception(_('No selected secret was found'), 404);
            }
            Audit::identify('fossecret', 0, implode(',', $done));
            Audit::markOutcome(
                Audit::ALLOWED,
                'deleted ' . implode(',', $done)
            );
            self::_sendDone(_('Secret deleted!'), _('Secret Delete Success'));
        } catch (\Exception $e) {
            self::sendFail($e, _('Secret Delete Fail'));
        }
    }
    /**
     * Refuses the generic export. The list never carries a value, and no
     * export of this node is offered.
     *
     * @return void
     */
    public function export()
    {
        self::_notFound();
    }
    /**
     * Refuses the generic export list.
     *
     * @return void
     */
    public function getExportList()
    {
        self::_notFound();
    }
    /**
     * Refuses the generic export download.
     *
     * @return void
     */
    public function exportAll()
    {
        self::_notFound();
    }
    /**
     * Refuses the generic JSON export.
     *
     * @param string $scopeClass unused
     * @param bool   $truncated  unused
     *
     * @return string never returns
     */
    public function exportJson(string $scopeClass, bool &$truncated): string
    {
        self::_notFound();
        return '';
    }
    /**
     * Refuses the one-row export (FOGPage::exportRow(), ADR 0055), as the
     * generic JSON export is refused: a secret never leaves by an export.
     *
     * @param int $id unused
     *
     * @return array|null never returns
     */
    public function exportRow(int $id): ?array
    {
        self::_notFound();
        return null;
    }
    /**
     * Refuses the generic import form.
     *
     * @return void
     */
    public function import()
    {
        self::_notFound();
    }
    /**
     * Refuses the generic import.
     *
     * @return void
     */
    public function importPost()
    {
        self::_notFound();
    }
    /**
     * Refuses the generic import text.
     *
     * @param string $text   unused
     * @param bool   $isJson unused
     *
     * @return array never returns
     */
    public function importText(string $text, bool $isJson, bool $remote = false): array
    {
        self::_notFound();
        return [];
    }
    /**
     * Refuses the generic delete.
     *
     * @return void
     */
    public function delete()
    {
        self::_notFound();
    }
    /**
     * Refuses the generic bulk delete. sub=deletesecret is the delete.
     *
     * @return void
     */
    public function deletemulti()
    {
        self::_notFound();
    }
    /**
     * Refuses the generic AD info read.
     *
     * @return void
     */
    public function adInfo()
    {
        self::_notFound();
    }
    /**
     * Refuses the generic kernel fetch.
     *
     * @return void
     */
    public function kernelfetch()
    {
        self::_notFound();
    }
    /**
     * Refuses the generic init fetch.
     *
     * @return void
     */
    public function initrdfetch()
    {
        self::_notFound();
    }
    /**
     * Refuses the generic client configure.
     *
     * @return void
     */
    public function configure()
    {
        self::_notFound();
    }
    /**
     * Refuses the generic client authorize, which rotates a host's tokens.
     *
     * @return void
     */
    public function authorize()
    {
        self::_notFound();
    }
    /**
     * Refuses the generic client info request.
     *
     * @return void
     */
    public function requestClientInfo()
    {
        self::_notFound();
    }
    /**
     * Refuses the generic clear of a host's client key. fossecret.edit must
     * not reset a host.
     *
     * @return void
     */
    public function clearAES()
    {
        self::_notFound();
    }
    /**
     * Refuses the generic clear of power management tasks.
     *
     * @return void
     */
    public function clearPMTasks()
    {
        self::_notFound();
    }
    /**
     * Refuses the generic wake on LAN.
     *
     * @return void
     */
    public function wakeEmUp()
    {
        self::_notFound();
    }
    /**
     * Refuses the generic power management form.
     *
     * @param bool $ondemand unused
     *
     * @return void
     */
    public function newPMDisplay($ondemand = false)
    {
        self::_notFound();
    }
    /**
     * Refuses the generic search across every class.
     *
     * @return string never returns
     */
    public function unisearch()
    {
        self::_notFound();
        return '';
    }
    /**
     * Answers a generic sub this page does not offer.
     *
     * @return void
     */
    private static function _notFound()
    {
        header('Content-type: application/json');
        self::jsonSend(
            HTTPResponseCodes::HTTP_NOT_FOUND,
            (string)json_encode(
                ['error' => _('Not found'), 'title' => _('FOS Secrets')]
            )
        );
    }
    /**
     * Saves one secret: a new name when $create, a new value otherwise.
     *
     * The value is read raw from the POST body: the boot's trim of every
     * request value must not change a secret. It is sealed before the model
     * sees it and is never put in an audit row or an answer.
     *
     * @param bool $create true for sub=addsecret, false for sub=editsecret
     *
     * @return void
     */
    private function _write(bool $create)
    {
        self::checkAuthAndCSRF();
        header('Content-type: application/json');
        $title = $create ? _('Secret Create Fail') : _('Secret Update Fail');
        try {
            $name = trim((string)filter_input(INPUT_POST, 'name'));
            $value = (string)filter_input(INPUT_POST, 'value');
            if (!FosSecret::validName($name)) {
                throw new \Exception(
                    _(
                        'The name must start with a capital letter and hold '
                        . 'only capital letters, digits and underscores, up '
                        . 'to 64 characters.'
                    ),
                    400
                );
            }
            if ('' === $value || strlen($value) > FosSecret::MAX_BYTES) {
                throw new \Exception(
                    sprintf(
                        _('The value must be 1 to %d bytes.'),
                        FosSecret::MAX_BYTES
                    ),
                    400
                );
            }
            $id = FosSecretManager::idByName($name);
            if ($create && $id > 0) {
                throw new \Exception(
                    _('A secret with this name exists. Use Replace value.'),
                    HTTPResponseCodes::HTTP_CONFLICT
                );
            }
            if (!$create && $id < 1) {
                throw new \Exception(
                    _('No secret has this name. Use Add secret.'),
                    HTTPResponseCodes::HTTP_NOT_FOUND
                );
            }
            $sealed = FosSecret::seal($value);
            if (null === $sealed) {
                throw new \Exception(
                    _(
                        'The server has no key to protect a secret, so '
                        . 'nothing was saved.'
                    ),
                    HTTPResponseCodes::HTTP_INTERNAL_SERVER_ERROR
                );
            }
            $Secret = new FosSecret($create ? 0 : $id);
            $Secret
                ->set('name', $name)
                ->set('secretValue', $sealed)
                ->set('user', (string)self::$FOGUser->get('name'))
                ->set('date', self::niceDate()->format('Y-m-d H:i:s'));
            if ($create) {
                // A plain INSERT (#2928): a secret added after idByName()
                // above is refused, not replaced by a holder of
                // fossecret.create alone.
                $Secret->plainInsert();
            }
            try {
                $secretSaved = $Secret->save();
            } catch (DuplicateKey $e) {
                throw new \Exception(
                    _('A secret with this name exists. Use Replace value.'),
                    HTTPResponseCodes::HTTP_CONFLICT
                );
            }
            if (!$secretSaved) {
                throw new \Exception(
                    _('The secret could not be saved.'),
                    HTTPResponseCodes::HTTP_INTERNAL_SERVER_ERROR
                );
            }
            Audit::identify('fossecret', (int)$Secret->get('id'), $name);
            Audit::markOutcome(
                Audit::ALLOWED,
                ($create ? 'created ' : 'replaced the value of ') . $name
            );
            self::_sendDone(
                $create ? _('Secret added!') : _('Secret updated!'),
                $create ? _('Secret Create Success') : _('Secret Update Success')
            );
        } catch (\Exception $e) {
            self::sendFail($e, $title);
        }
    }
    /**
     * Sends the answer of a write that worked.
     *
     * @param string $msg   the message
     * @param string $title the title
     *
     * @return void
     */
    private static function _sendDone($msg, $title)
    {
        self::jsonSend(
            HTTPResponseCodes::HTTP_ACCEPTED,
            (string)json_encode(['msg' => $msg, 'title' => $title])
        );
    }
}
