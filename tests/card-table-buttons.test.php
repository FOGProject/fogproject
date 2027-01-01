<?php
/**
 * The buttons below a table in a card or a tab: side, order, color and menu
 * (#4041, "Button color and alignment" in CLAUDE.md).
 *
 * Left: the destructive action (red), what breaks something that works now
 * (amber), then what acts on the ticked rows as one group (gray). Right: only
 * what makes or fetches something new, and the rightmost is the primary.
 *
 * Each page method is drawn as it is for a user, and the buttons are read from
 * the markup. An action that the user may not use is not drawn, and the other
 * buttons of the row stay.
 *
 * DB-free. Usage: php tests/card-table-buttons.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Items\HardwareModel;
use FOG\Items\Host;
use FOG\Items\Image;
use FOG\Items\Role;
use FOG\Items\Snapin;
use FOG\Items\StorageGroup;
use FOG\Items\User;

require_once __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('card-table-buttons');
$db = FogTestHarness::fakeDb();
// The Image Stores page has a button only when there is a store, and ImageStores
// reads through the connection itself.
$noStore = $db->pdo;
$oneStore = new class extends FogFakePdo {
    public function prepare($sql)
    {
        return new FogFakeStatement([[
            'istID' => 5, 'istName' => '', 'ngmID' => 1, 'ngmMemberName' => 'node1', 'ngmIsEnabled' => '1', 'ispPath' => '/images',
            'ispAttachedStoreID' => 5, 'ispNodeID' => 1, 'snpID' => null
        ]]);
    }
};
FogTestHarness::setStatic('FOGPage', 'showhtml', true);
$viewer = (new User())->set('id', 3)->set('name', 'viewer');
foreach (['FOGBase', 'Authorization'] as $class) {
    FogTestHarness::setStatic($class, 'FOGUser', $viewer);
}

/** Draws one page method for a user who holds $perms. It echoes the HTML or returns it. */
$draw = static function ($node, $sub, $class, $method, array $perms, array $arguments = []) use ($db, $oneStore, $noStore) {
    $db->pdo = 'imagestores' === $node ? $oneStore : $noStore;
    FogTestHarness::setStatic('Authorization', '_registry', null);
    FogTestHarness::setStatic('Authorization', '_permCache', [3 => $perms]);
    $GLOBALS['node'] = $node;
    $GLOBALS['sub'] = $sub;
    $ref = new \ReflectionClass('FOG\\Pages\\' . $class);
    $page = $ref->newInstanceWithoutConstructor();
    $obj = $ref->getProperty('obj');
    $obj->setAccessible(true);
    $edited = [
        'image' => Image::class,
        'snapin' => Snapin::class,
        'storagegroup' => StorageGroup::class,
        'user' => User::class,
        'role' => Role::class,
        'hardwaremodel' => HardwareModel::class
    ][$node] ?? Host::class;
    $obj->setValue($page, (new $edited())->set('id', 7)->set('name', 'x'));
    $call = $ref->getMethod($method);
    $call->setAccessible(true);
    ob_start();
    echo $call->invoke($page, ...$arguments);
    return (string)ob_get_clean();
};

/**
 * The first element of a class, as the page draws it.
 *
 * @param string $html  the page
 * @param string $class the class of the element
 *
 * @return \DOMElement|null
 */
$first = static function ($html, $class) {
    $dom = new \DOMDocument();
    @$dom->loadHTML('<?xml encoding="utf-8"?><body>' . $html . '</body>');
    $found = (new \DOMXPath($dom))->query(
        "//*[contains(concat(' ', @class, ' '), ' $class ')]"
    );
    $node = $found ? $found->item(0) : null;
    return $node instanceof \DOMElement ? $node : null;
};

/** One button: color, ID and text. */
$one = static function (\DOMElement $button) {
    $color = preg_match('/\bbtn-(\w+)/', $button->getAttribute('class'), $m) ? $m[1] : '?';
    return "$color " . $button->getAttribute('id') . '=' . trim($button->textContent);
};

/**
 * The buttons of a row as the user sees them, from left to right:
 * 'danger a=A, secondary b=B [c=C] | primary d=D'. The bar parts the two
 * sides, and the brackets hold a menu.
 */
$read = static function (?\DOMElement $box) use ($one) {
    if (null === $box) {
        return 'no row';
    }
    $sides = ['float-start' => [], 'float-end' => []];
    foreach ($box->childNodes as $child) {
        if (!$child instanceof \DOMElement) {
            continue;
        }
        $classes = explode(' ', $child->getAttribute('class'));
        $side = current(array_intersect(array_keys($sides), $classes));
        if (!$side) {
            return 'no side: ' . $child->getAttribute('class');
        }
        if ('button' === $child->tagName) {
            $sides[$side][] = $one($child);
            continue;
        }
        $buttons = $child->getElementsByTagName('button');
        $menu = [];
        $arrow = '';
        foreach ($buttons as $i => $button) {
            $class = $button->getAttribute('class');
            if ('button' !== $button->getAttribute('type')) {
                return 'not type="button": ' . $button->getAttribute('id');
            }
            if (false !== strpos($class, 'dropdown-toggle-split')) {
                $arrow = preg_match('/\bbtn-(\w+)/', $class, $m) ? $m[1] : '?';
            } elseif (false !== strpos($class, 'dropdown-item')) {
                $menu[] = $button->getAttribute('id') . '=' . trim($button->textContent);
            } elseif ($i > 0) {
                return 'a second button in one group: ' . $button->getAttribute('id');
            }
        }
        if (!$buttons->length || $child->getElementsByTagName('a')->length) {
            return 'a group with no button, or a link in its menu';
        }
        $main = $one($buttons->item(0));
        if (0 !== strpos($main, $arrow . ' ')) {
            return "the arrow is $arrow beside $main";
        }
        $sides[$side][] = $main . ' [' . implode(', ', $menu) . ']';
    }
    // Floats on the right: the first in the markup is the rightmost.
    return implode(', ', $sides['float-start']) . ' | '
        . implode(', ', array_reverse($sides['float-end']));
};

$tokenGroup = 'secondary apitoken-enable-selected=Enable selected [apitoken-disable-selected=Disable selected]';
$paneGroup = 'secondary apitokenEnable=Enable selected [apitokenDisable=Disable selected]';
$clientGroup = 'secondary oauthclient-enable-selected=Enable selected [oauthclient-disable-selected=Disable selected]';
$macGroup = 'secondary macaddress-table-update-image=Mark selected image ignore ['
    . 'macaddress-table-update-unimage=Unmark selected image ignore, '
    . 'macaddress-table-update-client=Mark selected client ignore, '
    . 'macaddress-table-update-unclient=Unmark selected client ignore, '
    . 'macaddress-table-update-pending=Mark selected pending, '
    . 'macaddress-table-update-unpending=Unmark selected pending]';
$firmwareGroup = 'secondary firmware-approve=Approve selected [firmware-exclude=Exclude selected]';
$approveMacs = 'secondary approve=Approve selected [approveAll=Approve all matching]';
$apply = 'warning hardwaremodel-apply=Apply rules now';
$minimums = 'danger hardwaremodel-minimum-remove=Remove selected, '
    . 'secondary hardwaremodel-minimum-edit=Edit selected | '
    . 'primary hardwaremodel-minimum-add=Add firmware minimum';
$toggles = static function ($prefix) {
    return "secondary {$prefix}Enable=Enable selected [{$prefix}Disable=Disable selected]";
};
$scopeLeft = 'danger scopeDelete=Delete selected, secondary scopeEdit=Edit selected';
$reservationLeft = 'danger reservationDelete=Delete selected, secondary reservationEdit=Edit selected, '
    . $toggles('reservation');
$primaryGroup = static function ($node) {
    return "danger $node-storagegroup-remove=Remove selected, "
        . "secondary $node-storagegroup-primary-send=Make primary | "
        . "primary $node-storagegroup-send=Add selected";
};
$makeMaster = 'secondary storagegroup-storagenode-master-send=Make master | primary storagegroup-storagenode-send=Add selected';
$generationGroup = 'secondary image-generation-protect=Protect selected ['
    . 'image-generation-unprotect=Unprotect selected, image-generation-label=Edit label]';
$generations = 'danger image-generation-delete=Delete selected, '
    . "secondary image-generation-restore=Restore selected, $generationGroup | ";

$accessGroup = 'secondary userEnable=Enable selected [userDisable=Disable selected, '
    . 'userApiOn=Turn on API access, userApiOff=Turn off API access]';

// A boot directory with one file: without one, the tab draws no table.
$bootDir = (string)tempnam(sys_get_temp_dir(), 'fog-boot-');
unlink($bootDir);
mkdir($bootDir);
file_put_contents($bootDir . '/bzImage', 'x');
register_shutdown_function(static function () use ($bootDir) {
    unlink($bootDir . '/bzImage');
    rmdir($bootDir);
});
FogTestHarness::setStatic('FOGBase', '_settingsFileChecked', true);
FogTestHarness::setStatic('FOGBase', '_settingsCache', [
    'FOG_TFTP_PXE_KERNEL_DIR' => ['value' => $bootDir, 'ts' => time()]
]);

// [node, sub, class, method, [[permissions, the row], ...], arguments of the method].
$rows = [
    // The other tab fetches new files, so the right side is empty (#4206).
    ['kernels', 'kernel', 'KernelManagement', '_bootFileTable', [
        [['settings.view', 'settings.edit'], 'danger bootfile-delete=Delete selected, '
            . 'secondary bootfile-keep=Keep selected [bootfile-unkeep=Stop keeping selected], '
            . 'secondary bootfile-default=Set as default | '],
        [['settings.view'], 'no row']
    ]],
    ['user', 'list', 'UserManagement', 'process', [
        [['*'], "danger deleteSelected=Delete selected, $accessGroup | primary createnew=Add"],
        [['user.view', 'user.edit'], "$accessGroup | "],
        [['user.view'], 'no row']
    ]],
    // Nobody adds a generation by hand, so the right side is empty (#4209).
    ['image', 'edit', 'ImageManagement', 'imageGenerations', [
        [['*'], $generations],
        [['image.view', 'image.create', 'image.delete', 'image.edit'], $generations],
        [['image.view', 'image.delete'], 'danger image-generation-delete=Delete selected | '],
        [['image.view', 'image.create'], 'secondary image-generation-restore=Restore selected | '],
        [['image.view', 'image.edit'], "$generationGroup | "],
        [['image.view'], 'no row']
    ]],
    ['image', 'edit', 'ImageManagement', 'imageStoragegroups', [
        [['*'], $primaryGroup('image')],
        [['image.view', 'image.edit'], $primaryGroup('image')]
    ]],
    ['snapin', 'edit', 'SnapinManagement', 'snapinStoragegroups', [
        [['*'], $primaryGroup('snapin')],
        [['snapin.view', 'snapin.edit'], $primaryGroup('snapin')]
    ]],
    // A node is moved and never removed, so there is no Remove selected (#4223).
    ['storagegroup', 'edit', 'StorageGroupManagement', 'storagegroupStoragenodes', [
        [['*'], $makeMaster],
        [['storagegroup.view', 'storagegroup.edit'], $makeMaster]
    ]],
    ['user', 'edit', 'UserManagement', '_userBearerTokens', [
        [['*'], "danger apitoken-delete-selected=Delete selected, $tokenGroup | primary issuetoken=Issue Token"],
        [['apitoken.view', 'apitoken.edit'], "$tokenGroup | "],
        [['apitoken.view', 'apitoken.create', 'apitoken.delete'], 'danger apitoken-delete-selected=Delete selected | primary issuetoken=Issue Token'],
        [['apitoken.view'], 'no row']
    ]],
    ['user', 'edit', 'UserManagement', '_userOAuthClients', [
        [['*'], "danger oauthclient-delete-selected=Delete selected, warning oauthclient-rotate-selected=Rotate secret, $clientGroup | primary oauthclient-create=Create Client"],
        [['oauthclient.view', 'oauthclient.edit'], "warning oauthclient-rotate-selected=Rotate secret, $clientGroup | "],
        [['oauthclient.view', 'oauthclient.create', 'oauthclient.delete'], 'danger oauthclient-delete-selected=Delete selected | primary oauthclient-create=Create Client']
    ]],
    ['apitokens', 'list', 'ApiTokenManagement', 'index', [
        [['*'], "danger deleteSelected=Delete selected, $paneGroup | primary issuetoken=Issue Token"],
        [['apitoken.view', 'apitoken.edit'], "$paneGroup | "],
        [['apitoken.view', 'apitoken.create', 'apitoken.delete'], 'danger deleteSelected=Delete selected | primary issuetoken=Issue Token']
    ]],
    ['webhooks', 'list', 'WebhookManagement', 'index', [
        [['*'], 'danger deleteSelected=Delete selected | primary webhookCreate=Create Webhook'],
        [['webhook.view', 'webhook.delete', 'webhook.create'], 'danger deleteSelected=Delete selected, secondary webhookViewDeliveries=View deliveries | primary webhookCreate=Create Webhook'],
        [['webhook.view'], 'secondary webhookViewDeliveries=View deliveries | ']
    ]],
    ['webhooks', 'edit', 'WebhookManagement', '_editDeliveries', [
        [['*'], 'secondary webhookRedeliverSelected=Redeliver selected | ']
    ]],
    ['host', 'pending', 'HostManagement', 'pending', [
        [['*'], 'danger delete=Delete selected, secondary approve=Approve selected | '],
        [['host.view', 'host.edit'], 'secondary approve=Approve selected | '],
        [['host.view', 'host.delete'], 'danger delete=Delete selected | ']
    ]],
    ['host', 'pendingMacs', 'HostManagement', 'pendingMacs', [
        [['*'], "danger delete=Delete selected, $approveMacs | "],
        [['host.view'], 'no row']
    ]],
    ['host', 'pendingAgents', 'HostManagement', 'pendingAgents', [
        [['*'], 'danger deny=Deny selected, secondary approve=Approve selected [selectHost=Select host] | '],
        [['host.view'], 'no row']
    ]],
    ['host', 'agentTokens', 'HostManagement', 'agentTokens', [
        [['*'], 'danger revoke=Revoke selected | primary mint=Create token'],
        [['host.view', 'host.create'], ' | primary mint=Create token'],
        [['host.view', 'host.delete'], 'danger revoke=Revoke selected | ']
    ]],
    ['host', 'edit', 'HostManagement', 'hostMacaddress', [
        [['*'], "danger macaddress-table-delete=Delete selected, $macGroup | primary macaddress-add=Add New MAC Address"]
    ]],
    ['firmware', 'list', 'FirmwareManagement', 'index', [
        [['*'], "danger firmware-clear=Clear selected, $firmwareGroup | primary firmware-fetch-approved=Fetch approved firmware"],
        [['firmware.view'], 'no row']
    ]],
    ['bootpins', 'list', 'BootPinManagement', 'index', [
        [['*'], 'danger deleteSelected=Revoke selected, secondary bootpinReveal=Reveal PIN | '],
        [['task.task'], 'danger deleteSelected=Revoke selected | ']
    ]],
    ['imagestores', 'list', 'ImageStoreManagement', 'index', [
        [['*'], 'secondary imagestore-rename=Edit | '],
        [['storagenode.view', 'storagenode.edit'], 'secondary imagestore-rename=Edit | '],
        [['storagenode.view'], 'no row']
    ]],
    ['ipxe', 'recentlydeleted', 'IpxeManagement', 'recentlydeleted', [
        [['*'], 'danger recentlyDeletedPurge=Delete permanently, secondary recentlyDeletedRestore=Restore selected | '],
        [['ipxe.view', 'ipxe.create'], 'secondary recentlyDeletedRestore=Restore selected | '],
        [['ipxe.view', 'ipxe.delete'], 'danger recentlyDeletedPurge=Delete permanently | ']
    ]],
    // Each row has its own permission, so the script turns the buttons on.
    ['recyclebin', 'list', 'RecycleBinManagement', 'index', [
        [['*'], 'danger recycleBinPurge=Delete permanently, secondary recycleBinRestore=Restore selected | '],
        [['host.view'], 'danger recycleBinPurge=Delete permanently, secondary recycleBinRestore=Restore selected | ']
    ]],
    ['hardwaremodel', 'list', 'HardwareModelManagement', 'index', [
        [['*'], "danger deleteSelected=Delete selected, $apply | "],
        [['hardwaremodel.view', 'hardwaremodel.edit', 'host.edit'], "$apply | "],
        [['hardwaremodel.view', 'hardwaremodel.edit', 'hardwaremodel.delete'], 'danger deleteSelected=Delete selected | ']
    ]],
    ['hardwaremodel', 'edit', 'HardwareModelManagement', 'hardwaremodelRules', [
        [['*'], "danger hardwaremodel-rule-remove=Remove selected, $apply, secondary hardwaremodel-rule-edit=Edit selected | primary hardwaremodel-rule-add=Add rule"],
        [['hardwaremodel.view', 'hardwaremodel.create', 'hardwaremodel.delete'], 'danger hardwaremodel-rule-remove=Remove selected | primary hardwaremodel-rule-add=Add rule'],
        [['hardwaremodel.view', 'hardwaremodel.edit'], 'secondary hardwaremodel-rule-edit=Edit selected | ']
    ]],
    // A minimum needs both permissions (#4208).
    ['hardwaremodel', 'edit', 'HardwareModelManagement', '_firmwareMinimums', [
        [['*'], $minimums],
        [['hardwaremodel.view', 'hardwaremodel.edit', 'firmware.approve'], $minimums],
        [['hardwaremodel.view', 'hardwaremodel.edit'], 'no row'],
        [['hardwaremodel.view', 'firmware.approve'], 'no row'],
        [['hardwaremodel.view'], 'no row']
    ]],
    ['hardwaremodel', 'unassigned', 'HardwareModelManagement', 'unassigned', [
        [['*'], "$apply, secondary hardwaremodel-assign=Assign model to selected | primary hardwaremodel-create-rule=Create rule from selected"],
        [['host.view', 'host.edit', 'hardwaremodel.view'], 'secondary hardwaremodel-assign=Assign model to selected | '],
        [['host.view', 'hardwaremodel.view', 'hardwaremodel.create'], ' | primary hardwaremodel-create-rule=Create rule from selected']
    ]],
    ['role', 'edit', 'RoleManagement', 'roleTaskType', [
        [['*'], 'secondary tasktype-allow=Allow selected [tasktype-deny=Do not allow selected] | '],
        [['role.view', 'role.edit'], 'secondary tasktype-allow=Allow selected [tasktype-deny=Do not allow selected] | '],
        [['role.view'], 'no row']
    ]],
    ['storagenode', 'edit', 'StorageNodeManagement', 'storagenodeAddresses', [
        [['*'], 'danger storagenode-addresses-remove=Remove selected | primary storagenode-addresses-add=Add address'],
        [['storagenode.view', 'storagenode.edit'], 'no row'],
        [['storagenode.view'], 'no row']
    ]],
    ['storagenode', 'edit', 'StorageNodeManagement', '_poolsCard', [
        [['*'], 'danger storagenode-pools-remove=Remove selected, secondary storagenode-pools-edit=Edit selected | primary storagenode-pools-add=Add storage pool'],
        [['storagenode.view', 'storagenode.edit'], 'secondary storagenode-pools-edit=Edit selected | '],
        [['storagenode.view'], 'no row']
    ], [[], 'fogproject']],
    // Download fetches the selected certificate, for each user of the page (#4228).
    ['about', 'certificates', 'FOGConfigurationPage', '_certificateChain', [
        [['*'], ' | primary certificate-download=Download'],
        [['settings.view'], ' | primary certificate-download=Download']
    ], [['certificates' => [['slot' => 'root', 'present' => true, 'subject' => 'CN = root']]]]],
    // The page decides who may edit, and draws the table for that. The
    // arguments are $canEdit and, for Scopes, $siteOnly or, for Reservations,
    // $canGroup (#4204).
    ['network', 'netscopes', 'NetworkManagement', '_scopesTable', [
        [['*'], "$scopeLeft, " . $toggles('scope') . ' | primary scopeAdd=Add scope']
    ], [true, false]],
    ['network', 'netscopes', 'NetworkManagement', '_scopesTable', [
        [['settings.edit'], "$scopeLeft | primary scopeAdd=Add scope"]
    ], [true, true]],
    ['network', 'netscopes', 'NetworkManagement', '_scopesTable', [
        [['settings.view'], 'no row']
    ], [false, false]],
    ['network', 'netreservations', 'NetworkManagement', '_reservationsTable', [
        [['settings.edit', 'group.view'], $reservationLeft
            . ' | secondary reservationGroup=Reserve a group, primary reservationAdd=Add reservation']
    ], [true, true]],
    ['network', 'netreservations', 'NetworkManagement', '_reservationsTable', [
        [['*'], $reservationLeft . ' | primary reservationAdd=Add reservation']
    ], [true, false]],
    ['network', 'netreservations', 'NetworkManagement', '_reservationsTable', [
        [['settings.view'], 'no row']
    ], [false, false]],
    ['network', 'netdnsrecords', 'NetworkManagement', '_dnsRecordsTable', [
        [['*'], 'danger dnsRecordDelete=Delete selected, secondary dnsRecordEdit=Edit selected, '
            . $toggles('dnsRecord') . ' | primary dnsRecordAdd=Add DNS record']
    ], [true]],
    ['network', 'netdnsrecords', 'NetworkManagement', '_dnsRecordsTable', [
        [['settings.view'], 'no row']
    ], [false]],
    // The argument is whether FOG can add a VLAN on this system. Confirm is in
    // the line above the table (#4205).
    ['network', 'netvlans', 'NetworkManagement', '_vlansTable', [
        [['*'], 'danger vlanRemove=Remove selected | primary vlanAdd=Add VLAN']
    ], [true]],
    ['network', 'netvlans', 'NetworkManagement', '_vlansTable', [
        [['network.vlan'], 'danger vlanRemove=Remove selected | ']
    ], [false]],
    ['network', 'netdns', 'NetworkManagement', '_dnsEditCards', [
        [['*'], 'danger netdnsRemove=Remove selected | primary netdnsAdd=Add server name']
    ], [['external' => false, 'extra' => []], true]],
    ['network', 'netdns', 'NetworkManagement', '_dnsEditCards', [
        [['settings.view'], 'no row']
    ], [['external' => false, 'extra' => []], false]]
];

$t = new FogChecks();
$html = [];
foreach ($rows as $row) {
    list($node, $sub, $class, $method, $cases) = $row;
    foreach ($cases as list($perms, $want)) {
        $page = $draw($node, $sub, $class, $method, $perms, $row[5] ?? []);
        $got = $read($first($page, 'btn-actionbox'));
        $t->check(
            "$class::$method(), " . implode(' ', $perms) . ":\n      want $want\n      got  $got",
            $want === $got
        );
        if ('_bootFileTable' === $method) {
            $t->check(
                "$class::$method(), " . implode(' ', $perms) . ': the table is there',
                false !== strpos($page, '<table id="bootfile-table"')
            );
        }
        if (['*'] === $perms) {
            $html[$method . ' ' . $node] = $page;
        }
    }
}

// A card with no table: the button is in the footer, and only the side changed.
$got = $read($first($draw('webhooks', 'edit', 'WebhookManagement', '_editSecret', ['*']), 'card-footer'));
$t->check(
    "WebhookManagement::_editSecret(): Rotate secret is amber on the left, got $got",
    'warning webhook-rotate=Rotate secret | ' === $got
);

// Nothing is ticked in this table, so its button is in the footer too (#4224).
foreach ([
    ' | primary image-verify=Verify Image' => ['image.view', 'image.edit'],
    'no row' => ['image.view']
] as $want => $perms) {
    $got = $read($first($draw('image', 'edit', 'ImageManagement', 'imageIntegrity', $perms), 'card-footer'));
    $t->check(
        'ImageManagement::imageIntegrity(), ' . implode(' ', $perms) . ": want $want, got $got",
        $want === $got
    );
}

// The Software grid has its buttons in the card footer, beside its dialogs and
// the "Unsaved changes" badge, which are not buttons of the row (#4218).
$softwareRow = static function ($page, $slug) use ($first, $read) {
    $footer = $first($page, 'card-footer');
    foreach ($footer ? iterator_to_array($footer->childNodes) : [] as $child) {
        if ($child instanceof \DOMElement
            && ("$slug-dirty" === $child->getAttribute('id')
            || in_array('modal', explode(' ', $child->getAttribute('class')), true))
        ) {
            $footer->removeChild($child);
        }
    }
    return $read($footer);
};
foreach ([
    'host' => 'HostManagement',
    'group' => 'GroupManagement',
    'bundle' => 'BundleManagement'
] as $node => $class) {
    $slug = "$node-software";
    $left = "danger $slug-remove-selected=Remove selected | ";
    $link = "secondary $slug-link=Link software";
    $save = ", primary $slug-save=Save changes";
    foreach ([
        [['*'], false, "$left$link [$slug-create=Create New Software]$save"],
        [["$node.view", "$node.edit"], false, "$left$link$save"],
        [['*'], true, "$left$link$save"],
        [["$node.view"], false, 'no row']
    ] as list($perms, $locked, $want)) {
        $got = $softwareRow(
            $draw($node, 'edit', $class, 'renderSoftwareGrid', $perms, [$slug, $node, '', $locked]),
            $slug
        );
        $t->check(
            "$class::renderSoftwareGrid(), " . implode(' ', $perms) . ($locked ? ', locked' : '')
            . ":\n      want $want\n      got  $got",
            $want === $got
        );
    }
}

// Exclude alone is the button, with no menu: makeActionGroup() takes the first
// action that the user may use. The two firmware actions share one permission
// today, so the helper is asked.
$alone = \FOG\Base\FOGPage::actionBox(\FOG\Base\FOGPage::makeActionGroup(
    [['id' => 'firmware-exclude', 'text' => 'Exclude selected']],
    'left'
));
$t->check(
    'one action alone has no arrow',
    'secondary firmware-exclude=Exclude selected | ' === $read($first($alone, 'btn-actionbox'))
);

// Every row says what to select first, and the two actions that need another
// selection keep their own words.
foreach ($html as $name => $page) {
    $box = $first($page, 'btn-actionbox');
    $t->check(
        "$name: the row carries the hint",
        $box && 'Select one or more rows first' === $box->getAttribute('data-select-hint')
    );
}
$t->check(
    'Reveal PIN keeps its own hint and starts off',
    1 === preg_match('/id="bootpinReveal"[^>]*disabled="disabled" data-hint="Select one PIN that can be revealed"/', $html['index bootpins'])
);
$off = [];
foreach ([
    'Delete" class="btn btn-danger float-start" type="button" disabled="disabled"',
    'Edit" class="btn btn-secondary float-start" type="button" disabled="disabled" data-hint="Select one row"',
    'Enable" disabled="disabled" data-hint="Select one or more disabled rows"',
    'Disable" disabled="disabled" data-hint="Select one or more enabled rows"'
] as $props) {
    $off[] = substr_count($html['_scopesTable network'], 'id="scope' . $props);
}
$t->check(
    'the four buttons of the ticked scopes start off, with their hints, got ' . implode(', ', $off),
    [1, 1, 1, 1] === $off
);
$t->check(
    'Edit selected of the firmware minimums says to select one row, and starts off',
    1 === preg_match('/id="hardwaremodel-minimum-edit"[^>]*disabled="disabled" data-hint="Select one row"/', $html['_firmwareMinimums hardwaremodel'])
);
foreach (['image', 'snapin'] as $node) {
    $t->check(
        "Make primary of $node keeps its own hint and starts off",
        1 === preg_match(
            '/id="' . $node . '-storagegroup-primary-send"[^>]*disabled="disabled"[^>]*data-hint="Select one associated group that is not the primary group\."/',
            $html[$node . 'Storagegroups ' . $node]
        )
    );
}
$t->check(
    'Make master keeps its own hint and starts off',
    1 === preg_match(
        '/id="storagegroup-storagenode-master-send"[^>]*disabled="disabled"[^>]*data-hint="Select one node of this group that is not the master\."/',
        $html['storagegroupStoragenodes storagegroup']
    )
);
$t->check(
    'View deliveries keeps its own hint and starts off',
    1 === preg_match(
        '/id="webhookViewDeliveries"[^>]*disabled="disabled" data-hint="Select one webhook"/',
        $draw('webhooks', 'list', 'WebhookManagement', 'index', ['webhook.view'])
    )
);

// The script posts each MAC action to the URL and with the method of its button.
$macs = $first($html['hostMacaddress host'], 'btn-actionbox');
$posting = 0;
foreach ($macs ? $macs->getElementsByTagName('button') : [] as $button) {
    $posting += 'post' === $button->getAttribute('method')
        && false !== strpos($button->getAttribute('action'), 'tab=host-macaddress') ? 1 : 0;
}
$t->check("Delete selected and the six MAC actions carry their post, got $posting", 7 === $posting);

$t->finish();
