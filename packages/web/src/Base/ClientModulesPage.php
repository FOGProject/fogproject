<?php
/**
 * The page "Agent/Client Settings", which two nodes show.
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

use FOG\Assign\Resolver;
use FOG\Auth\Authorization;
use FOG\Items\Host;
use FOG\Items\Module;
use FOG\Pages\ServiceConfigurationPage;
use FOG\Router\HTTPResponseCodes;

/**
 * The page "Agent/Client Settings" (#4043): the client modules on the left, the
 * settings and the hosts of one module on the right.
 *
 * ServiceConfigurationPage (node=service) and ModuleManagement (node=module)
 * show it. The gate checks only the permission of the node in the URL, and the
 * page carries the data of both. So each part checks its own permission here:
 * the settings need service.view, the hosts and the counts need module.view.
 *
 * Each public method is a sub on both nodes. A method that draws or reads the
 * data of one node only is private or static, so it is not a sub.
 */
trait ClientModulesPage
{
    /**
     * The page, for a request with no sub or with sub=list.
     *
     * @param mixed ...$args Not used. FOGPage::index() declares it.
     *
     * @return void
     */
    public function index(...$args)
    {
        $this->overview();
    }
    /**
     * The page, for sub=edit&id=N: the address of the old edit page.
     *
     * @return void
     */
    public function edit()
    {
        $this->overview();
    }
    /**
     * The page. With an ID in the URL, that module is selected.
     *
     * @return void
     */
    public function overview()
    {
        if (false === self::$showhtml) {
            return;
        }
        $this->title = _('Settings and hosts of each client module');
        $Module = $this->_requestedModule();
        echo '<div class="card mb-3">';
        echo '<div class="card-body">';
        echo _('Download the FOG client and its utilities on the client page.');
        echo ' <a href="../management/index.php?node=client">';
        echo _('Open the client page');
        echo '</a>';
        echo '</div>';
        echo '</div>';
        // fog.service.overview.js fills it, on both nodes.
        echo self::renderOverviewShell(
            [
                'slug' => 'modules',
                'node' => $this->node,
                'listSub' => 'getOverviewModules',
                'itemsKey' => 'modules',
                'badgeKey' => 'hosts',
                'selected' => $Module ? (int)$Module->get('id') : 0,
                'listTitle' => _('Client Modules'),
                'searchLabel' => _('Search modules'),
                'emptyText' => _('Select a module to see its settings and its hosts.'),
                'i18n' => [
                    'noItems' => _('No module matches.'),
                    'loadFail' => _('Unable to load this module.')
                ]
            ]
        );
    }
    /**
     * The settings and the hosts of one module, as an HTML fragment.
     *
     * @return void
     */
    public function overviewPane()
    {
        $Module = $this->_requestedModule();
        if (!$Module) {
            self::objectNotFound($this->node, '');
            return;
        }
        echo '<div class="card card-primary card-outline">';
        echo '<div class="card-header">';
        echo '<h4 class="card-title">'
            . \Initiator::e((string)$Module->get('name')) . '</h4>';
        echo '</div>';
        echo '<div class="card-body">'
            . \Initiator::e((string)$Module->get('description')) . '</div>';
        if (Authorization::can('service.view')) {
            ServiceConfigurationPage::moduleSettings($Module);
        }
        echo '</div>';
        if (Authorization::can('module.view')) {
            $this->_hostsCard($Module);
        }
    }
    /**
     * The modules for the list on the left, as JSON.
     *
     * With module.view, each has the number of hosts where it is on. Without,
     * it has no number, and its badgeClass makes fog.overview.js draw no badge.
     *
     * @return void
     */
    public function getOverviewModules()
    {
        header('Content-type: application/json');
        $counts = Authorization::can('module.view') ? self::_hostCounts() : null;
        $out = [];
        foreach (self::_overviewModules(trim((string)self::requestParam('search', ''))) as $row) {
            $item = ['id' => (int)$row['id'], 'name' => (string)$row['name']];
            if (null === $counts) {
                $item['badgeClass'] = 'text-bg-secondary';
            } else {
                $item['hosts'] = $counts[$item['id']] ?? 0;
            }
            $out[] = $item;
        }
        $this->jsonSend(
            HTTPResponseCodes::HTTP_SUCCESS,
            json_encode(['modules' => $out, 'more' => false])
        );
    }
    /**
     * The module that the request names. An unknown one ends the request.
     *
     * FOGPage's constructor has loaded it on node=module. On node=service there
     * is no object and no scope check of a module, so both are done here.
     *
     * @return Module|null null when the request names none
     */
    private function _requestedModule(): ?Module
    {
        global $id;
        if (!isset($id)) {
            return null;
        }
        if (!$this->obj instanceof Module) {
            $this->obj = is_numeric($id) ? new Module($id) : null;
            if (!$this->obj || !$this->obj->isValid()) {
                $this->obj = null;
                self::objectNotFound($this->node, $id);
                return null;
            }
            Authorization::requirePageObjectScope('module', $id);
        }
        return $this->obj;
    }
    /**
     * The modules by name, with no limit: there are nine, and those of plugins.
     *
     * @param string $search Text that the name must contain; '' for all.
     *
     * @return array[] id, name
     */
    private static function _overviewModules($search): array
    {
        $where = Authorization::scopedObjectWhere('module', '`modules`.`id`');
        $sql = 'SELECT `modules`.`id` AS `id`, `modules`.`name` AS `name` '
            . 'FROM `modules` WHERE 1=1'
            . (null === $where ? '' : ' AND (' . $where . ')');
        $binds = [];
        if ('' !== $search) {
            // A literal match: % and _ in the search are not wildcards.
            $sql .= " AND `modules`.`name` LIKE :search ESCAPE '!'";
            $binds[':search'] = '%'
                . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $search)
                . '%';
        }
        $rows = self::$DB->query($sql . ' ORDER BY `modules`.`name` ASC', [], $binds)
            ->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get();
        // PDODB answers no rows with false, and (array)false is [false].
        return is_array($rows) ? $rows : [];
    }
    /**
     * On how many hosts each module is on: from the host, from a group or from
     * the default. Only the hosts that this user may see, without the pending
     * and the temporary ones.
     *
     * @return array module ID => number; a module that is on nowhere is not in it
     */
    private static function _hostCounts(): array
    {
        $sql = 'SELECT `hosts`.`hostID` AS `id` FROM `hosts` WHERE `hosts`.`hostPending` = 0';
        foreach (
            [
                Authorization::scopedObjectWhere('host', '`hosts`.`hostID`'),
                Host::regularHostWhere('`hosts`.`hostID`')
            ] as $where
        ) {
            $sql .= null === $where ? '' : ' AND (' . $where . ')';
        }
        $rows = self::$DB->query($sql)
            ->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get();
        $counts = [];
        // In parts, so a large fleet does not put every row in memory at once.
        foreach (array_chunk(is_array($rows) ? $rows : [], 1000) as $part) {
            foreach (Resolver::resolveModules(array_column($part, 'id')) as $moduleIDs) {
                foreach ($moduleIDs as $moduleID) {
                    $counts[$moduleID] = ($counts[$moduleID] ?? 0) + 1;
                }
            }
        }
        return $counts;
    }
    /**
     * The hosts of a module, with Add and Remove for a user with module.edit.
     *
     * The script sends the grid to node=module&sub=getHostsList.
     *
     * @param Module $Module the module
     *
     * @return void
     */
    private function _hostsCard(Module $Module)
    {
        $mayEdit = self::mayPost('module', 'edit');
        $this->renderAssocTab(
            'module-host',
            _('Module Host Associations'),
            _('Host Name'),
            'host',
            'btn btn-primary float-end',
            _('The number on the left also counts hosts that get this module from a group or from the default.'),
            '',
            '',
            $mayEdit,
            '',
            false,
            $mayEdit,
            '../management/index.php?node=module&sub=edit&id='
                . (int)$Module->get('id') . '&tab=module-host'
        );
    }
}
