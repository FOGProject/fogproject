<?php
/**
 * The box "WIM imaging readiness" and its button, for the pages that show it.
 *
 * PHP version 7.4+
 *
 * @category Page
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Base;

use FOG\Audit\Audit;
use FOG\Auth\Authorization;
use FOG\Items\Image;
use FOG\Items\StorageNode;
use FOG\Router\HTTPResponseCodes;
use FOG\Util\WimEdition;
use FOG\Util\WimReadiness;

/**
 * The box "WIM imaging readiness" and its button (#3670).
 *
 * The WinPE Boot Media and Image edit pages use it, and the WinPE Boot Media
 * Overview (#3842). The page draws an empty box. setupWimReadiness() in
 * fog.common.js then asks getWimReadiness for the lines, so the page itself
 * makes no check.
 *
 * The button posts the plan that the dialog showed: each storage node ID with
 * the switches to turn on. The server computes the plan again and refuses a
 * post that is not the same, so nothing changes that the user did not see.
 */
trait WimReadinessPage
{
    /**
     * The image whose storage nodes the box shows.
     *
     * @throws \Exception 404 when this object has no box
     *
     * @return Image|null null for every enabled storage node
     */
    abstract protected function wimReadinessImage(): ?Image;
    /**
     * Draws the empty box. It must not be inside a form: the dialog posts on
     * its own.
     *
     * @param bool $forServer Whether the page shows the server and not one
     *                        object. The requests of the box then name no
     *                        object, so they still work after the object that
     *                        the page has selected is deleted.
     *
     * @return void
     */
    protected function wimReadinessBox(bool $forServer = false): void
    {
        $id = $forServer ? 0 : (int)$this->obj->get('id');
        // No ID when there is no object: FOGPage answers id=0 with 404.
        $url = '?node=' . $this->node . ($id > 0 ? '&id=' . $id : '') . '&sub=';
        echo '<div class="card card-primary card-outline" id="wim-readiness" data-url="'
            . \Initiator::e($url . 'getWimReadiness') . '" data-send="'
            . \Initiator::e($url . 'wimturnon') . '" data-error="'
            . \Initiator::e(_('Could not check')) . '">';
        echo '<div class="card-header"><h4 class="card-title">';
        echo _('WIM imaging readiness');
        echo '</h4></div>';
        echo '<div class="card-body">' . _('Loading, please wait...') . '</div>';
        if ($this->_mayTurnOnWim()) {
            echo '<div class="card-footer">';
            // Hidden until the answer has a plan.
            echo self::makeButton(
                'wim-readiness-open',
                _('Turn on for WIM imaging'),
                'btn btn-primary float-end d-none',
                'type="button"'
            );
            echo '</div>';
        }
        echo '</div>';
    }
    /**
     * Draws the dialog of the button. Echo it after the tabs: a modal inside
     * a pane sits in its stacking context.
     *
     * @return void
     */
    protected function wimReadinessDialog(): void
    {
        if (!$this->_mayTurnOnWim()) {
            return;
        }
        echo self::makeModal(
            'wim-readiness-modal',
            '<h4 class="modal-title">' . _('Turn on for WIM imaging') . '</h4>',
            '',
            self::makeButton(
                'wim-readiness-cancel',
                _('Cancel'),
                'btn btn-outline-secondary float-start',
                'type="button" data-bs-dismiss="modal"'
            )
            . self::makeButton(
                'wim-readiness-send',
                _('Turn on'),
                'btn btn-primary float-end',
                'type="button"'
            )
        );
    }
    /**
     * Answers the box: its lines, the plan of the button and the text of the
     * dialog. A pure read.
     *
     * @return void
     */
    public function getWimReadiness()
    {
        // Nothing below writes the session. A check can wait on the network,
        // and an open session would hold every other request of the page.
        if (PHP_SESSION_ACTIVE === session_status()) {
            session_write_close();
        }
        header('Content-type: application/json');
        try {
            $image = $this->wimReadinessImage();
            $html = '<ul class="list-unstyled">'
                . self::_wimLines(WimReadiness::server())
                . '</ul>';
            $plan = [];
            try {
                $all = WimReadiness::nodes($image);
                list($nodes, $others) = self::_visibleWimNodes($all);
                foreach ($nodes as $node) {
                    $html .= self::_wimNodeHtml($node);
                }
                if ($others) {
                    $html .= '<p>' . _('Other storage nodes are not shown') . '</p>';
                } elseif ([] === $all) {
                    $html .= self::_wimNodesLine(
                        WimReadiness::MISSING,
                        null === $image
                            ? _('There is no enabled storage node.')
                            : _('There is no enabled storage node for this image.')
                    );
                } elseif ((null === $image || !WimEdition::isEdition($image))
                    && !in_array(true, array_column($all, 'capture'), true)
                ) {
                    // Not for an edition: FOG never captures one.
                    $html .= self::_wimNodesLine(
                        WimReadiness::MISSING,
                        _('No enabled storage node takes captures.')
                    );
                }
                $plan = $this->_mayTurnOnWim() ? self::_wimPlan($nodes) : [];
            } catch (\Throwable $e) {
                self::logFault('WIM readiness nodes: ' . $e->getMessage());
                $html .= self::_wimNodesLine(WimReadiness::UNKNOWN, _('Could not check'));
            }
            $answer = [
                'content' => $html,
                'plan' => self::_wimPlanKey($plan),
                'dialog' => self::_wimDialogHtml($plan)
            ];
        } catch (\Exception $e) {
            self::sendFail($e, _('WIM Imaging Readiness Fail'));
        }
        static::jsonSend(HTTPResponseCodes::HTTP_SUCCESS, (string)json_encode($answer));
    }
    /**
     * Dispatch anchor for sub=wimturnon. A GET never does the work.
     *
     * @return void
     */
    public function wimturnon()
    {
        self::methodNotAllowed();
    }
    /**
     * The button: turns on Serve images over HTTPS, and Accept captures over
     * HTTPS on a node that takes captures, for the plan the dialog showed.
     *
     * Needs the edit permission of the page (the route) AND storagenode.edit
     * (here), and each posted node must be in the scope of the user. It turns
     * nothing off, and changes no path, no pin and no certificate.
     *
     * Each node is one save and one audit row. A node that fails does not
     * stop the others, and the answer names it.
     *
     * @return void
     */
    public function wimturnonPost()
    {
        static::checkAuthAndCSRF();
        header('Content-type: application/json');
        $title = _('Turn On WIM Imaging Fail');
        try {
            if (Authorization::refuses('storagenode.edit')) {
                throw new \Exception(
                    _('You do not have permission to perform this action.'),
                    HTTPResponseCodes::HTTP_FORBIDDEN
                );
            }
            $image = $this->wimReadinessImage();
            $posted = self::requestParam('plan', '');
            $posted = is_string($posted) ? $posted : '';
            self::_requireWimPlanScope($posted);
            list($nodes) = self::_visibleWimNodes(WimReadiness::nodes($image));
            $plan = self::_wimPlan($nodes);
            if ([] === $plan || self::_wimPlanKey($plan) !== $posted) {
                throw new \Exception(
                    _('The settings changed after the list was made. Nothing was changed. Check the new list.'),
                    HTTPResponseCodes::HTTP_CONFLICT
                );
            }
            list($done, $failed) = self::_turnOnWim($plan);
        } catch (\Exception $e) {
            self::sendFail($e, $title);
        }
        $count = sprintf('changed %d of %d storage nodes', count($done), count($plan));
        if ([] !== $failed) {
            Audit::markOutcome([] === $done ? Audit::FAILED : Audit::PARTIAL, $count);
            $text = [] === $done
                ? sprintf(_('Not changed: %s.'), implode(', ', $failed))
                : sprintf(
                    _('Changed: %1$s. Not changed: %2$s.'),
                    implode(', ', $done),
                    implode(', ', $failed)
                );
            static::jsonSend(
                HTTPResponseCodes::HTTP_INTERNAL_SERVER_ERROR,
                (string)json_encode(['error' => $text, 'title' => $title])
            );
        }
        Audit::markOutcome(Audit::ALLOWED, $count);
        static::jsonSend(
            HTTPResponseCodes::HTTP_ACCEPTED,
            (string)json_encode(
                [
                    'msg' => sprintf(_('Changed: %s.'), implode(', ', $done)),
                    'title' => _('Turn On WIM Imaging Success')
                ]
            )
        );
    }
    /**
     * Whether the user may use the button. The post checks both again.
     *
     * @return bool
     */
    private function _mayTurnOnWim(): bool
    {
        return Authorization::can($this->node . '.edit')
            && Authorization::can('storagenode.edit');
    }
    /**
     * The nodes that the user may see, by the rules of the storage node list,
     * with their checks.
     *
     * @param array $nodes What WimReadiness::nodes() returned.
     *
     * @return array [node ID => name, deploy, capture, checks; bool whether
     *               the user may not see some of them]
     */
    private static function _visibleWimNodes(array $nodes): array
    {
        if (!Authorization::can('storagenode.view')) {
            // The same answer with and without nodes.
            return [[], true];
        }
        $scope = Authorization::scopedObjectIDs('storagenode');
        $visible = null === $scope
            ? $nodes
            : array_intersect_key($nodes, array_flip(array_map('intval', $scope)));
        foreach ($visible as $id => $node) {
            $visible[$id]['checks'] = WimReadiness::node(new StorageNode($id), $node['capture']);
        }
        return [$visible, count($visible) < count($nodes)];
    }
    /**
     * What the button would change: only switches that are off, only on a node
     * with a TLS pin that the user may edit.
     *
     * @param array $nodes What _visibleWimNodes() returned.
     *
     * @return array node ID => ['name' => string, 'set' => string[], 'labels'
     *               => string[]], by ID
     */
    private static function _wimPlan(array $nodes): array
    {
        $plan = [];
        foreach ($nodes as $id => $node) {
            $set = WimReadiness::switchesToTurnOn($node['checks']);
            if ([] === $set || !Authorization::objectInScope('storagenode', $id)) {
                continue;
            }
            $labels = array_column($node['checks'], 'label', 'key');
            $plan[$id] = [
                'name' => $node['name'],
                'set' => $set,
                'labels' => array_map(
                    static function (string $key) use ($labels): string {
                        return $labels[$key];
                    },
                    $set
                )
            ];
        }
        ksort($plan);
        return $plan;
    }
    /**
     * The plan as the browser posts it: `3:serveHttps+acceptUpload,7:serveHttps`.
     *
     * @param array $plan What _wimPlan() returned.
     *
     * @return string '' for an empty plan
     */
    private static function _wimPlanKey(array $plan): string
    {
        $parts = [];
        foreach ($plan as $id => $node) {
            $parts[] = $id . ':' . implode('+', $node['set']);
        }
        return implode(',', $parts);
    }
    /**
     * Refuses a posted plan that names a node out of the scope of the user,
     * as the storage node edit page does.
     *
     * A node that was deleted is out of the scope of a user who is bound to
     * some nodes. It gets this answer too, and not the 409: the difference
     * would tell that user which node IDs exist.
     *
     * @param string $posted The posted plan.
     *
     * @throws \Exception 403, after one DENIED audit row.
     *
     * @return void
     */
    private static function _requireWimPlanScope(string $posted): void
    {
        // Unique, so a long post costs one check for each node.
        foreach (array_unique(array_map('intval', explode(',', $posted))) as $id) {
            if (!Authorization::objectInScope('storagenode', $id)) {
                Authorization::recordInlineDenied('storagenode.edit', 'storagenode', $id);
                throw new \Exception(
                    _('You do not have permission to perform this action.'),
                    HTTPResponseCodes::HTTP_FORBIDDEN
                );
            }
        }
    }
    /**
     * Saves the plan, one node at a time.
     *
     * @param array $plan What _wimPlan() returned.
     *
     * @return array [names that changed, names that did not]
     */
    private static function _turnOnWim(array $plan): array
    {
        $header = Audit::current();
        $done = [];
        $failed = [];
        foreach ($plan as $id => $node) {
            // Its own row, and current while the node saves, so the changed
            // fields attach to it.
            $row = Audit::record(
                [
                    'type' => Audit::STORAGENODE_WIM_TURNED_ON,
                    'subjectType' => 'storagenode',
                    'subjectID' => $id,
                    'subjectLabel' => $node['name'],
                    'permission' => 'storagenode.edit',
                    'renderable' => 1,
                    'text' => 'set ' . implode(', ', $node['set']) . ' to 1'
                ]
            );
            try {
                $StorageNode = new StorageNode($id);
                foreach ($node['set'] as $field) {
                    $StorageNode->set($field, 1);
                }
                if (!$StorageNode->isValid() || !$StorageNode->save()) {
                    throw new \Exception('the storage node was not saved');
                }
                $done[] = $node['name'];
            } catch (\Throwable $e) {
                self::logFault('WIM readiness node ' . $id . ': ' . $e->getMessage());
                if ($row) {
                    Audit::markOutcome(Audit::FAILED);
                }
                $failed[] = $node['name'];
            }
            Audit::restoreCurrent($header);
        }
        return [$done, $failed];
    }
    /**
     * The lines of some checks.
     *
     * @param array $checks What WimReadiness::server() or node() returned.
     *
     * @return string
     */
    private static function _wimLines(array $checks): string
    {
        $badges = [
            WimReadiness::READY => ['success', _('Ready')],
            WimReadiness::MISSING => ['danger', _('Missing')],
            WimReadiness::UNKNOWN => ['warning', _('Unknown')],
            WimReadiness::INFO => ['info', _('Information')]
        ];
        $html = '';
        foreach ($checks as $check) {
            list($color, $word) = $badges[$check['state']];
            $html .= '<li class="mb-1"><span class="badge text-bg-' . $color . '">' . $word . '</span> '
                . \Initiator::e($check['label']);
            if ('' !== $check['text']) {
                $html .= ': ' . \Initiator::e($check['text']);
            }
            if (in_array($check['state'], [WimReadiness::MISSING, WimReadiness::UNKNOWN], true)
                && self::_mayOpenWimLink($check['url'])
            ) {
                $html .= ' <a href="' . \Initiator::e($check['url']) . '">' . _('Open the page') . '</a>';
            }
            $html .= '</li>';
        }
        return $html;
    }
    /**
     * One line about the storage nodes as a whole.
     *
     * @param string $state A WimReadiness state.
     * @param string $text  What is wrong.
     *
     * @return string
     */
    private static function _wimNodesLine(string $state, string $text): string
    {
        return '<ul class="list-unstyled">' . self::_wimLines(
            [
                [
                    'label' => _('Storage nodes'),
                    'state' => $state,
                    'text' => $text,
                    'url' => '?node=storagenode'
                ]
            ]
        ) . '</ul>';
    }
    /**
     * Whether the user may open the page that fixes a check.
     *
     * @param string $url The page, `?node=...`.
     *
     * @return bool
     */
    private static function _mayOpenWimLink(string $url): bool
    {
        parse_str(ltrim($url, '?'), $query);
        return Authorization::can(
            Authorization::resolvePagePermission(
                (string)($query['node'] ?? ''),
                (string)($query['sub'] ?? ''),
                false
            )
        );
    }
    /**
     * One storage node of the box.
     *
     * @param array $node One entry of _visibleWimNodes().
     *
     * @return string
     */
    private static function _wimNodeHtml(array $node): string
    {
        $html = '<h5>' . \Initiator::e($node['name']);
        if ($node['capture']) {
            $html .= ' <span class="badge text-bg-secondary">' . _('Takes captures') . '</span>';
        }
        $html .= '</h5><ul class="list-unstyled">' . self::_wimLines($node['checks']) . '</ul>';
        $checks = array_column($node['checks'], null, 'key');
        if (WimReadiness::MISSING === $checks['ip']['state']) {
            $html .= '<p>'
                . _('Set the IP address of this storage node first. "Turn on for WIM imaging" does not change a node with no address.')
                . '</p>';
        } elseif (WimReadiness::MISSING === $checks['pin']['state']
            && WimReadiness::CERTIFICATES === $checks['pin']['url']
        ) {
            $html .= '<p>'
                . _('This storage node is this server. Set up HTTPS for this server first. "Turn on for WIM imaging" does not change a node with no pin.')
                . '</p>';
        } elseif (WimReadiness::MISSING === $checks['pin']['state']) {
            $html .= '<p>'
                . _('Set the TLS pin of this storage node first. "Turn on for WIM imaging" does not change a node with no pin.')
                . '</p>';
        }
        return $html;
    }
    /**
     * The text of the dialog: each node and each setting that will change.
     *
     * @param array $plan What _wimPlan() returned.
     *
     * @return string
     */
    private static function _wimDialogHtml(array $plan): string
    {
        if ([] === $plan) {
            return '';
        }
        $html = '<p>'
            . _('These settings will be turned on. They apply to every image, snapin and boot file on the storage node, not only to WIM images.')
            . '</p><ul>';
        foreach ($plan as $node) {
            $html .= '<li><strong>' . \Initiator::e($node['name']) . '</strong>: '
                . \Initiator::e(implode(', ', $node['labels'])) . '</li>';
        }
        return $html . '</ul>';
    }
}
