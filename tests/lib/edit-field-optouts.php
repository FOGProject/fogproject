<?php
/**
 * The pinned opt-out allowlist of the edit-field identity work (#2748).
 *
 * Read by tests/edit-field-ratchet.test.php, and, through efdOptOut() in
 * tests/lib/edit-field-db.php, by the per-page database tests.
 *
 * Per page class, every input name that may carry fogNoField(). An entry is
 * [reason, writes]:
 *
 *   reason: why the input is not declared.
 *   writes: what a post of that input may write, as one string:
 *             'none'                      writes nothing
 *             'columns: a, b'             columns of the edited row; each name
 *                                         is a model key, or a raw column name
 *                                         when the column has no model key
 *             'tables: x, y'              rows of other tables
 *             'columns: a; tables: x'     both
 *           The per-page database tests assert exactly this (slice 4a and 4b pages);
 *           the ratchet checks the grammar of every entry.
 *
 * An opt-out input that is not on its page's list fails the ratchet, so a new
 * opt-out is a visible edit to this file. A class with an opt-out input and no
 * entry fails too (the check fails closed): give it a list, or an empty array.
 *
 * The rule: an input is DECLARED when it has one column it chiefly writes.
 * Its side effects are listed, not hidden: Snapin snapinfileexist is declared
 * file, and the post also writes hash and size; Printer printertype is
 * declared config, and the post also writes port when the port is blank. An
 * input is OPTED OUT when it writes no column, several columns equally, a
 * secret, or a different model, or when it is posted to another sub.
 *
 * The Host list is the set the page opts out today; the reasons come from the
 * comments beside each input in HostManagement. The `writes` of the slice 2
 * and 3 pages come from their reasons and from their own database tests.
 */

const RATCHET_OPTOUTS = [
    'HardwareModel' => [
        'firmwareMinimumGuid' => ['identifies the device policy in a separate table', 'tables: hardwareModelFirmwareMinimums'],
        'firmwareMinimumVersion' => ['writes the minimum version for the selected device', 'tables: hardwareModelFirmwareMinimums'],
        'firmwareMinimumFormat' => ['writes the fwupd version format for the selected device', 'tables: hardwareModelFirmwareMinimums'],
        'firmwareMinimumRemove' => ['removes the selected device policy', 'tables: hardwareModelFirmwareMinimums'],
    ],
    'Host' => [
        'key' => ['the product key is resolved against the stored one before it is written', 'columns: productKey'],
        'lastping' => ['server-owned, shown disabled, never posted', 'none'],
        'agentcheckin' => ['server-owned, shown disabled, never posted', 'none'],
        'agentupdatestate' => ['server-owned, shown disabled, never posted', 'none'],
        'agentseats' => ['server-owned, shown disabled, never posted', 'none'],
        'sbstate' => ['server-owned report of the machine, no editable rendering (ADR 0029)', 'none'],
        'sbenrollfresh' => ['server-owned, shown read-only', 'none'],
        'remotesource' => ['the binding of the host, shown read-only', 'none'],
        'newMac' => ['adds a row to another model (hostMAC)', 'tables: hostMAC'],
        'newMacDesc' => ['adds a row to another model (hostMAC)', 'tables: hostMAC'],
        'macadd' => ['posts a MAC action, not a host column', 'tables: hostMAC'],
        'macdescMac' => ['the MAC row editor writes a hostMAC row, not a host column', 'tables: hostMAC'],
        'macdescDesc' => ['the MAC row editor writes a hostMAC row, not a host column', 'tables: hostMAC'],
        'macdescHost' => ['the MAC row editor writes a hostMAC row, not a host column', 'tables: hostMAC'],
        'domainpassword' => ['a secret, never declared', 'columns: ADPass'],
        // DirectoryRejoin::configure() writes hostDirectory and cancels the
        // owner's PREPARED placement rows (directoryPlacementIntent).
        'rejoin_allow_create' => ['posts a directory operation, not a host column', 'tables: directoryPlacementIntent, hostDirectory'],
        'rejoin_clear_review' => ['posts a directory operation, not a host column', 'tables: hostDirectory'],
        'rejoin_clear_attempt' => ['posts a directory operation, not a host column', 'tables: hostDirectory'],
        // DirectoryPlacementIntent::clearIntentReview() cancels one placement row.
        'rejoin_clear_intent' => ['posts a directory operation, not a host column', 'tables: directoryPlacementIntent'],
        'rejoin_clear_intent_guid' => ['posts a directory operation, not a host column', 'tables: directoryPlacementIntent'],
        'rejoin_retry' => ['posts a directory operation, not a host column', 'tables: directoryPlacementIntent, hostDirectory'],
        'rejoin_confirm_target' => ['posts a directory operation, not a host column', 'tables: directoryPlacementIntent, hostDirectory'],
        'rejoin_target_guid' => ['posts a directory operation, not a host column', 'tables: directoryPlacementIntent, hostDirectory'],
        'rejoin_settings_present' => ['posts a directory operation, not a host column', 'tables: directoryPlacementIntent, hostDirectory'],
        'scheduleCronMin' => ['writes a powerManagement row (another model)', 'tables: powerManagement'],
        'scheduleCronHour' => ['writes a powerManagement row (another model)', 'tables: powerManagement'],
        'scheduleCronDOM' => ['writes a powerManagement row (another model)', 'tables: powerManagement'],
        'scheduleCronMonth' => ['writes a powerManagement row (another model)', 'tables: powerManagement'],
        'scheduleCronDOW' => ['writes a powerManagement row (another model)', 'tables: powerManagement'],
        'pmadd' => ['writes a powerManagement row (another model)', 'tables: powerManagement'],
        'action' => ['writes a powerManagement row (another model)', 'tables: powerManagement'],
        'pu' => ['writes the Inventory row (another model)', 'tables: inventory'],
        'other1' => ['writes the Inventory row (another model)', 'tables: inventory'],
        'other2' => ['writes the Inventory row (another model)', 'tables: inventory'],
        'hardwaremodel' => ['one choice (auto, none or a model) writes the model id and the Manual flag together (#2651)', 'columns: hardwareModelID, hardwareModelManual'],
        'tme' => ['writes the HostAutoLogout row (another model)', 'tables: hostAutoLogOut'],
        'site' => ['the site tab writes the site association (another model)', 'tables: siteHostMembers']
    ],
    // The Group power tab. The cron form writes one groupPowerManagement row
    // (about the group). The instant form fans out to the member hosts:
    // Wake On LAN sends packets and writes nothing, any other action inserts
    // one powerManagement row per member host (slice 4b).
    'Group' => [
        'scheduleCronMin' => ['writes a groupPowerManagement row (another model)', 'tables: groupPowerManagement'],
        'scheduleCronHour' => ['writes a groupPowerManagement row (another model)', 'tables: groupPowerManagement'],
        'scheduleCronDOM' => ['writes a groupPowerManagement row (another model)', 'tables: groupPowerManagement'],
        'scheduleCronMonth' => ['writes a groupPowerManagement row (another model)', 'tables: groupPowerManagement'],
        'scheduleCronDOW' => ['writes a groupPowerManagement row (another model)', 'tables: groupPowerManagement'],
        'pmadd' => ['writes a groupPowerManagement row (another model)', 'tables: groupPowerManagement'],
        'action' => [
            'the cron form writes a groupPowerManagement row, the instant form a powerManagement row per member host',
            'tables: groupPowerManagement, powerManagement'
        ],
        'pmaddod' => [
            'selects the instant branch, which writes a powerManagement row per member host (another model)',
            'tables: powerManagement'
        ],
        'site' => ['the site tab writes the site association (another model)', 'tables: siteGroupMembers'],
        'andHosts' => ['the delete confirm box, posted to sub=delete: it deletes the member hosts', 'none']
    ],
    // Slice 4b.
    'RegProfile' => [
        'nextnumber' => [
            'written by compare-and-set SQL after save() (RegProfile::changeNextNumber), outside save()\'s conflict check',
            'columns: nextNumber'
        ],
        'nextnumbershown' => ['a guard value for nextnumber, never written', 'none']
    ],
    'UserGroup' => [
        'site' => ['the site tab writes the site association (another model)', 'tables: siteUserGroupMembers']
    ],
    // Slice 4c. The Role permission and Task Types tabs write RolePermission
    // rows (Role::save() raises its own EditConflict for them, 'permissions').
    'Role' => [
        'allperm' => ['the Administrator box writes RolePermission rows (another model)', 'tables: rolePermissions'],
        'permission[]' => ['each box is a RolePermission row (another model)', 'tables: rolePermissions'],
        'nobox[]' => ['each hidden input names a RolePermission row with no box, to keep it (another model)', 'none'],
        'tasktypeall' => ['the all-task-types box writes a RolePermission row (another model)', 'tables: rolePermissions'],
        'tasktype[]' => ['each hidden input is a RolePermission row (another model)', 'tables: rolePermissions']
    ],
    // Slice 4c. The password secrets never carry a declaration, so a 409
    // shows none of them. returnlocal is declared authsource and is not
    // listed here. The legacy token is a write-only secret and is declared
    // (token, #2776): see the const WRITE_ONLY_SECRETS in
    // tests/edit-field-ratchet.test.php.
    'User' => [
        'password' => ['a secret, never declared; the post writes only the password column', 'columns: password'],
        'password_name' => ['the password confirm box, read only by the create, which refuses it empty', 'none'],
        'authsource' => ['a read-only display, never read', 'none'],
        // #3158 U5a: shown as Enabled, stored as users.uDisabled.
        'enabled' => ['the Enabled box is inverted into the disabled column', 'columns: disabled'],
        'site' => ['the site tab writes the site association (another model)', 'tables: siteUserMembers']
    ],
    'Image' => [
        'andFile' => ['the delete confirm box, posted to sub=delete', 'none']
    ],
    'Printer' => [
        'printercopy' => ['fills the other inputs in the browser, writes no column', 'none']
    ],
    'Snapin' => [
        'andFile' => ['the delete confirm box, posted to sub=delete', 'none'],
        'argTypes' => ['the template picker only pre-fills the command fields in the browser', 'none'],
        'snapinfile' => ['a file upload: the post turns it into file, hash and size', 'columns: file, hash, size'],
        'action' => ['the radios set two columns, reboot and shutdown', 'columns: reboot, shutdown'],
        'snapincmd' => ['a read-only display of the built command', 'none']
    ],
    // The WinPE Boot Media page (#2914). Each upload is a file the server
    // stores on the storage host; the row records its hash and size.
    'Winpe' => [
        'winpebcd' => ['a file upload: the post stores the file and records its hash and size', 'columns: bcdSHA256, bcdSize'],
        'winpesdi' => ['a file upload: the post stores the file and records its hash and size', 'columns: sdiSHA256, sdiSize'],
        'winpewim' => ['a file upload: the post stores the file and records its hash and size', 'columns: wimSHA256, wimSize']
    ],
    // Slice 3b. The names are per page, not per form: StorageNode `interface`
    // is declared on the General tab and opted out on the Addresses tab, so
    // the render check requires a declared `interface` too.
    'StorageNode' => [
        'tlsPin' => ['shown disabled and never posted; service/nodecert.php writes the pin', 'none'],
        'regeneratekey' => ['a command the Regenerate node key button adds to the post; the server makes the key (write-only secret)', 'columns: key'],
        'addressaction' => ['the Addresses tab writes a nodeAddress row (another model)', 'tables: nodeAddresses'],
        'removeaddresses[]' => ['the Addresses tab writes a nodeAddress row (another model)', 'tables: nodeAddresses'],
        'address' => ['the Addresses tab writes a nodeAddress row (another model)', 'tables: nodeAddresses'],
        // The allowlist is by name, so this entry would also excuse an
        // undeclared General `interface`. It does not: the General `interface`
        // is guarded by the declared-names list in the render check, which
        // requires it to be declared. The entry covers the Addresses tab only.
        'interface' => ['on the Addresses tab only: it writes a nodeAddress row (another model)', 'tables: nodeAddresses']
    ],
    'Ipxe' => [
        'menupassword' => ['a secret held in a separate store (PxeMenuPassword), not a column', 'tables: pxeMenuPasswords'],
        'networks[]' => ['a scope association written to its own table, not a column', 'tables: pxeMenuScopes']
    ],
    // Slice 4a.
    'Site' => [
        'catchall' => [
            'not a $databaseFields key: Site::makeCatchAll() writes siteCatchAll, clears the previous catch-all site and audits the change',
            'columns: siteCatchAll; tables: auditChange, auditLog'
        ]
    ]
];

/**
 * Parse a `writes` string.
 *
 * @param mixed $writes the entry's writes value
 *
 * @return array|null ['columns' => sorted names, 'tables' => sorted names], or
 *                    null when the value is not a string in the grammar
 */
function efoParseWrites($writes)
{
    if (!is_string($writes)) {
        return null;
    }
    if ('none' === $writes) {
        return ['columns' => [], 'tables' => []];
    }
    $out = ['columns' => [], 'tables' => []];
    foreach (explode('; ', $writes) as $part) {
        if (1 !== preg_match('/^(columns|tables): (\w+(?:, \w+)*)$/', $part, $m)) {
            return null;
        }
        if ([] !== $out[$m[1]]) {
            return null;
        }
        $out[$m[1]] = explode(', ', $m[2]);
        sort($out[$m[1]]);
    }
    return $out;
}

/**
 * Is an allowlist entry a [reason, writes] pair, with a reason and a writes
 * value in the grammar?
 *
 * @param mixed $entry the entry
 *
 * @return bool
 */
function efoEntryOk($entry)
{
    return is_array($entry) && 2 === count($entry)
        && is_string($entry[0] ?? null) && '' !== trim($entry[0])
        && null !== efoParseWrites($entry[1] ?? null);
}
