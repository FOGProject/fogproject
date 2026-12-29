<?php
/**
 * The network profile: export, import preview and import apply (#2313 phase 7).
 *
 * A network profile is one JSON document that holds the whole network
 * configuration of a server: the Network Settings keys, the DHCP scopes, the
 * reservations, the VLANs and the iPXE menu limits. An administrator exports
 * it, and imports it back to restore it or to copy it to another server.
 *
 * Every object has a natural key and never a database id: a scope by name, a
 * reservation by family and client, a VLAN by parent interface and VLAN id, a
 * menu limit by menu name and scope name, a registration profile by name.
 *
 * This class is pure: no database, no file, no clock. The caller passes the
 * state of the server and the permissions of the user, and a callable for the
 * VLAN check that needs the server's files. The import never writes here. It
 * validates each object with the validator its own page runs, and sorts it as
 * Add, Change, Same or Refused. apply() hands the Add and Change objects to a
 * NetworkProfileWriter. The import never deletes.
 *
 * This class returns codes, never sentences. The page turns a code into a
 * translated string.
 *
 * PHP version 7.4+
 *
 * @category NetworkProfiles
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Net;

/**
 * The network profile: export, import preview and import apply.
 *
 * @category NetworkProfiles
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class NetworkProfiles
{
    /**
     * The value of the document's "format" key.
     *
     * @var string
     */
    const FORMAT = 'fog-network-profile';
    /**
     * The version of the document this code reads and writes.
     *
     * @var int
     */
    const VERSION = 1;
    /**
     * The largest document, in bytes.
     *
     * @var int
     */
    const MAX_BYTES = 1048576;
    /**
     * The most objects in one section.
     *
     * @var int
     */
    const MAX_ITEMS = 4096;
    /**
     * The sections, in the order an import applies them. A VLAN comes before
     * the scopes (a scope may name a confirmed VLAN), a scope before a
     * reservation (a reservation may sit in a scope) and before a menu limit
     * (a limit names a scope).
     *
     * @var array
     */
    const ORDER = ['settings', 'vlans', 'scopes', 'reservations', 'menuLimits'];
    /**
     * The keys of a reservation object that the validator reads.
     *
     * @var array
     */
    const RESERVATION_FIELDS = ['family', 'client', 'address', 'hostname'];
    /**
     * A text value of the document, as text.
     *
     * @param mixed $value the value
     *
     * @return string '' for null, yes or no for a bool, else the text
     */
    private static function _str($value): string
    {
        if (null === $value) {
            return '';
        }
        if (is_bool($value)) {
            return $value ? 'yes' : 'no';
        }
        return is_scalar($value) ? (string)$value : '';
    }
    /**
     * One key of an object, as text.
     *
     * @param mixed  $object the object
     * @param string $key    the key
     *
     * @return string '' when the key is absent or is not a scalar
     */
    private static function _pick($object, string $key): string
    {
        return is_array($object) && isset($object[$key])
            ? self::_str($object[$key])
            : '';
    }
    /**
     * Whether a key of an object is absent, null or an empty string.
     *
     * @param mixed  $object the object
     * @param string $key    the key
     *
     * @return bool
     */
    private static function _missingOrEmpty($object, string $key): bool
    {
        return !is_array($object)
            || !array_key_exists($key, $object)
            || null === $object[$key]
            || '' === $object[$key];
    }
    /**
     * Builds the document of this server.
     *
     * @param array  $state  config (NetworkServices::config()), scopes
     *                       (NetworkScopeManager::all()), reservations
     *                       (NetworkReservationManager::all()), vlans
     *                       (NetworkVlanManager::listing()), regProfiles (id
     *                       => name), storageNodes (id => node name),
     *                       storageGroups (id => group name), menus
     *                       (id => name) and menuPairs (each
     *                       menuID and scopeID)
     * @param array  $can    settings (bool), vlans (bool): the sections the
     *                       user may read. A section the user may not read is
     *                       left out and named in "omitted".
     * @param string $now    the export time, UTC, ISO 8601
     * @param string $server FOG_VERSION
     *
     * @return array the document
     */
    public static function export(
        array $state,
        array $can,
        string $now,
        string $server
    ): array {
        $doc = [
            'format' => self::FORMAT,
            'version' => self::VERSION,
            'exported' => $now,
            'server' => $server
        ];
        $omitted = [];
        $profiles = (array)($state['regProfiles'] ?? []);
        $scopeRows = (array)($state['scopes'] ?? []);

        if (!empty($can['settings'])) {
            // The keys the Network Settings page edits and nothing else:
            // currentValues() reads editableKeys() out of the config, so a
            // key of .fognetwork or .fogsettings that is not one of them
            // never reaches the document.
            $doc['settings'] = NetworkSettings::currentValues(
                (array)($state['config'] ?? [])
            );
            $scopes = [];
            $nodes = (array)($state['storageNodes'] ?? []);
            foreach ($scopeRows as $r) {
                $one = [
                    'name' => $r['name'],
                    'description' => $r['description'],
                    'family' => $r['family'],
                    'vlan' => $r['vlan'],
                    'kind' => $r['kind'],
                    'interface' => $r['interface'],
                    // null in both: a site with no network (#3688).
                    'network' => NetworkScopes::hasNetwork($r) ? $r['network'] : null,
                    'prefix' => NetworkScopes::hasNetwork($r) ? $r['prefix'] : null,
                    'rangeStart' => $r['rangeStart'],
                    'rangeEnd' => $r['rangeEnd'],
                    'router' => $r['router'],
                    'dns' => $r['dns'],
                    'leaseTime' => $r['leaseTime'],
                    'enabled' => (bool)$r['enabled'],
                    'bootFiles' => (bool)($r['bootFiles'] ?? false),
                    'regProfile' => null === $r['regProfileID']
                        ? null
                        : ($profiles[(int)$r['regProfileID']] ?? null)
                ];
                // Only a scope with an explicit list has the key, so an
                // export with no list still imports on a server without
                // this field. The names ascend.
                $nodeNames = [];
                foreach ((array)($r['storageNodeIDs'] ?? []) as $nodeId) {
                    if (isset($nodes[(int)$nodeId])) {
                        $nodeNames[] = (string)$nodes[(int)$nodeId];
                    }
                }
                if ([] !== $nodeNames) {
                    sort($nodeNames, SORT_STRING);
                    $one['storageNodes'] = $nodeNames;
                }
                // The storage group, by name, only when the scope names one
                // (#2960): an export with no group still imports on a server
                // without this field.
                $groups = (array)($state['storageGroups'] ?? []);
                $groupId = (int)($r['storageGroupID'] ?? 0);
                if ($groupId > 0 && isset($groups[$groupId])) {
                    $one['storageGroup'] = (string)$groups[$groupId];
                }
                $scopes[] = $one;
            }
            usort(
                $scopes,
                function ($a, $b) {
                    return strcmp($a['name'], $b['name']);
                }
            );
            $doc['scopes'] = $scopes;
            $reservations = [];
            foreach ((array)($state['reservations'] ?? []) as $r) {
                $reservations[] = [
                    'family' => $r['family'],
                    'client' => $r['client'],
                    'address' => $r['address'],
                    'hostname' => $r['hostname'],
                    'enabled' => (bool)$r['enabled']
                ];
            }
            usort(
                $reservations,
                function ($a, $b) {
                    return strcmp(
                        $a['family'] . ' ' . $a['client'],
                        $b['family'] . ' ' . $b['client']
                    );
                }
            );
            $doc['reservations'] = $reservations;
        } else {
            foreach (['settings', 'scopes', 'reservations'] as $name) {
                $omitted[$name] = 'permission';
            }
        }
        if (!empty($can['vlans'])) {
            $vlans = [];
            // A confirmed VLAN is configuration. A row that is pending,
            // awaiting confirmation, being removed or finished is not.
            foreach ((array)($state['vlans'] ?? []) as $r) {
                if ('confirmed' === $r['state'] && 'add' === $r['action']) {
                    $vlans[] = [
                        'parent' => $r['parent'],
                        'vid' => $r['vid'],
                        'address' => $r['address']
                    ];
                }
            }
            usort(
                $vlans,
                function ($a, $b) {
                    return [$a['parent'], $a['vid']] <=> [$b['parent'], $b['vid']];
                }
            );
            $doc['vlans'] = $vlans;
        } else {
            $omitted['vlans'] = 'permission';
        }
        if (!empty($can['settings'])) {
            $names = [];
            foreach ($scopeRows as $r) {
                $names[(int)$r['id']] = $r['name'];
            }
            $menus = (array)($state['menus'] ?? []);
            $limits = [];
            foreach ((array)($state['menuPairs'] ?? []) as $p) {
                $menu = $menus[(int)$p['menuID']] ?? null;
                $scope = $names[(int)$p['scopeID']] ?? null;
                if (null !== $menu && null !== $scope) {
                    $limits[] = ['menu' => $menu, 'scope' => $scope];
                }
            }
            usort(
                $limits,
                function ($a, $b) {
                    return [$a['menu'], $a['scope']] <=> [$b['menu'], $b['scope']];
                }
            );
            $doc['menuLimits'] = $limits;
        } else {
            $omitted['menuLimits'] = 'permission';
        }
        if ([] !== $omitted) {
            $doc['omitted'] = $omitted;
        }
        // The key order of the document: sections after the header.
        $order = [
            'format', 'version', 'exported', 'server', 'omitted', 'settings',
            'scopes', 'reservations', 'vlans', 'menuLimits'
        ];
        $sorted = [];
        foreach ($order as $key) {
            if (array_key_exists($key, $doc)) {
                $sorted[$key] = $doc[$key];
            }
        }
        return $sorted;
    }
    /**
     * The text of a document.
     *
     * @param array $doc export()
     *
     * @return string JSON
     */
    public static function encode(array $doc): string
    {
        // An empty settings object is {}, as a list would read as [].
        if (array_key_exists('settings', $doc) && [] === $doc['settings']) {
            $doc['settings'] = new \stdClass();
        }
        $text = json_encode(
            $doc,
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES
            | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE
        );
        return (false === $text ? '{}' : $text) . "\n";
    }
    /**
     * Reads the text of a document and checks its shape. Nothing in it is
     * trusted yet: preview() validates every object.
     *
     * @param string $text the uploaded text
     *
     * @return array doc (array, [] when refused), error ('' or too_large,
     *               not_json, not_profile, bad_version, bad_section,
     *               too_many), section (the section a bad_section or
     *               too_many names, '' otherwise)
     */
    public static function parse(string $text): array
    {
        $fail = function ($error, $section = '') {
            return ['doc' => [], 'error' => $error, 'section' => $section];
        };
        if (strlen($text) > self::MAX_BYTES) {
            return $fail('too_large');
        }
        if (0 === strncmp($text, "\xEF\xBB\xBF", 3)) {
            $text = substr($text, 3);
        }
        $doc = json_decode($text, true, 16);
        if (!is_array($doc) || [] === $doc
            || (array_keys($doc) === range(0, count($doc) - 1))
        ) {
            return $fail('not_json');
        }
        if (self::FORMAT !== ($doc['format'] ?? null)) {
            return $fail('not_profile');
        }
        if (self::VERSION !== ($doc['version'] ?? null)) {
            return $fail('bad_version');
        }
        foreach (self::ORDER as $name) {
            if (!array_key_exists($name, $doc)) {
                continue;
            }
            if (!is_array($doc[$name])) {
                return $fail('bad_section', $name);
            }
            if ('settings' === $name) {
                // An object. An empty one is [] after decoding.
                if ([] !== $doc[$name]
                    && array_keys($doc[$name]) === range(0, count($doc[$name]) - 1)
                ) {
                    return $fail('bad_section', $name);
                }
                continue;
            }
            if ([] !== $doc[$name]
                && array_keys($doc[$name]) !== range(0, count($doc[$name]) - 1)
            ) {
                return $fail('bad_section', $name);
            }
            if (count($doc[$name]) > self::MAX_ITEMS) {
                return $fail('too_many', $name);
            }
            foreach ($doc[$name] as $one) {
                if (!is_array($one)) {
                    return $fail('bad_section', $name);
                }
            }
        }
        return ['doc' => $doc, 'error' => '', 'section' => ''];
    }
    /**
     * An item of a preview.
     *
     * @param string $status  add, change, same or refused
     * @param string $label   what the page shows for the object
     * @param array  $changes each field, old, new
     * @param array  $errors  each field, code (and text for a reason that is
     *                        already a sentence)
     * @param array  $op      what apply() writes
     *
     * @return array
     */
    private static function _item(
        string $status,
        string $label,
        array $changes = [],
        array $errors = [],
        array $op = []
    ): array {
        return [
            'status' => $status,
            'label' => $label,
            'changes' => $changes,
            'errors' => $errors,
            'op' => $op
        ];
    }
    /**
     * A refused item for each object of a section.
     *
     * @param array    $objects the objects
     * @param callable $label   object => text
     * @param string   $code    the code of the reason
     * @param string   $text    the sentence of the reason, '' for none
     *
     * @return array the items
     */
    private static function _refuseAll(
        array $objects,
        callable $label,
        string $code,
        string $text = ''
    ): array {
        $items = [];
        foreach ($objects as $one) {
            $items[] = self::_item(
                'refused',
                $label($one),
                [],
                [['field' => '', 'code' => $code, 'text' => $text]]
            );
        }
        return $items;
    }
    /**
     * Finds the one id whose name matches a given name, ignoring case.
     *
     * @param string $given  the name in the document
     * @param array  $map    id => name
     * @param string $key    the field the error goes on
     * @param array  $errors the item's errors; gets missing_reference or
     *                       ambiguous
     *
     * @return int|null the id, null when none or more than one matches
     */
    private static function _resolveByName(
        string $given,
        array $map,
        string $key,
        array &$errors
    ): ?int {
        $hits = array_keys(
            array_filter(
                $map,
                function ($name) use ($given) {
                    return 0 === strcasecmp((string)$name, $given);
                }
            )
        );
        if ([] === $hits) {
            $errors[$key] = 'missing_reference';
            return null;
        }
        if (count($hits) > 1) {
            $errors[$key] = 'ambiguous';
            return null;
        }
        return (int)$hits[0];
    }
    /**
     * Turns an errors map into the list of an item.
     *
     * @param array $errors field => code
     *
     * @return array each field, code
     */
    private static function _errors(array $errors): array
    {
        $out = [];
        foreach ($errors as $field => $code) {
            $out[] = ['field' => (string)$field, 'code' => (string)$code];
        }
        return $out;
    }
    /**
     * The changes between two maps of text.
     *
     * @param array $old field => text
     * @param array $new field => text
     *
     * @return array each field, old, new, for a field that differs
     */
    private static function _diff(array $old, array $new): array
    {
        $out = [];
        foreach ($new as $field => $value) {
            $before = self::_str($old[$field] ?? '');
            $after = self::_str($value);
            if ($before !== $after) {
                $out[] = ['field' => (string)$field, 'old' => $before, 'new' => $after];
            }
        }
        return $out;
    }
    /**
     * Sorts every object of a document against the server, and writes
     * nothing. The page calls it for the preview and again, from the same
     * uploaded text, before it applies.
     *
     * @param array    $doc          parse()['doc']
     * @param array    $state        config, interfaces, disabled (settings,
     *                               scopes, reservations: the sentence why
     *                               the page cannot save, '' when it can),
     *                               scopes, vlans, reservations (each the
     *                               manager's rows), regProfiles (id =>
     *                               name), storageNodes (id => node name),
     *                               menus (id => name), managedMenus
     *                               (menu id => profile name), menuPairs
     * @param array    $can          settings, vlans, scopes, reservations,
     *                               menuLimits: bool, the permission to
     *                               import that section
     * @param callable $vlanRequest  (input, rows) => the result of
     *                               NetworkManagement::vlanRequest('add')
     *
     * @return array sections (name => items) and counts (add, change, same,
     *               refused)
     */
    public static function preview(
        array $doc,
        array $state,
        array $can,
        callable $vlanRequest
    ): array {
        $work = [
            'scopes' => array_values((array)($state['scopes'] ?? [])),
            'vlans' => array_values((array)($state['vlans'] ?? [])),
            'reservations' => array_values((array)($state['reservations'] ?? []))
        ];
        $sections = [];
        foreach (self::ORDER as $name) {
            $objects = isset($doc[$name]) && is_array($doc[$name])
                ? $doc[$name]
                : [];
            switch ($name) {
                case 'settings':
                    $sections[$name] = self::_settings($objects, $state, $can);
                    break;
                case 'vlans':
                    $sections[$name] = self::_vlans(
                        $objects,
                        $can,
                        $work,
                        $vlanRequest
                    );
                    break;
                case 'scopes':
                    $sections[$name] = self::_scopes($objects, $state, $can, $work);
                    break;
                case 'reservations':
                    $sections[$name] = self::_reservations(
                        $objects,
                        $state,
                        $can,
                        $work
                    );
                    break;
                default:
                    $sections[$name] = self::_menuLimits(
                        $objects,
                        $state,
                        $can,
                        $work
                    );
            }
        }
        $counts = ['add' => 0, 'change' => 0, 'same' => 0, 'refused' => 0];
        foreach ($sections as $items) {
            foreach ($items as $item) {
                $counts[$item['status']]++;
            }
        }
        return ['sections' => $sections, 'counts' => $counts];
    }
    /**
     * The settings section: one item, the Network Settings form.
     *
     * @param array $settings key => text
     * @param array $state    preview() $state
     * @param array $can      preview() $can
     *
     * @return array items
     */
    private static function _settings(array $settings, array $state, array $can): array
    {
        // A document with no settings holds none to import.
        if ([] === $settings) {
            return [];
        }
        $label = 'Network settings';
        if (empty($can['settings'])) {
            return [self::_item(
                'refused',
                $label,
                [],
                [['field' => '', 'code' => 'permission', 'text' => '']]
            )];
        }
        $reason = (string)($state['disabled']['settings'] ?? '');
        if ('' !== $reason) {
            return [self::_item(
                'refused',
                $label,
                [],
                [['field' => '', 'code' => 'disabled', 'text' => $reason]]
            )];
        }
        $config = (array)($state['config'] ?? []);
        // A profile exported before DHCP6_boot_only existed does not carry
        // it. Absent means unchanged, so it takes the server's current value
        // and the import is not refused as "missing". Every other absent key
        // stays "missing".
        if (!array_key_exists('DHCP6_boot_only', $settings)
            && in_array('DHCP6_boot_only', NetworkSettings::editableKeys($config), true)
        ) {
            $settings['DHCP6_boot_only'] = NetworkSettings::currentValues($config)['DHCP6_boot_only'];
        }
        $result = NetworkSettings::validate(
            $settings,
            $config,
            (array)($state['interfaces'] ?? [])
        );
        if ([] !== $result['errors']) {
            return [self::_item(
                'refused',
                $label,
                [],
                self::_errors($result['errors'])
            )];
        }
        $shown = NetworkSettings::currentValues($config);
        $new = [];
        foreach ($result['values'] as $key => $value) {
            // The installer's placeholder comment is shown as empty, as the
            // form shows it.
            $new[$key] = ('' !== $value && '#' === $value[0]) ? '' : $value;
        }
        $changes = self::_diff($shown, $new);
        return [self::_item(
            [] === $changes ? 'same' : 'change',
            $label,
            $changes,
            [],
            ['values' => $result['values']]
        )];
    }
    /**
     * The VLANs section. A VLAN is added, never changed or removed.
     *
     * @param array    $objects     the VLAN objects
     * @param array    $can         preview() $can
     * @param array    $work        the working rows (vlans)
     * @param callable $vlanRequest preview() $vlanRequest
     *
     * @return array items
     */
    private static function _vlans(
        array $objects,
        array $can,
        array &$work,
        callable $vlanRequest
    ): array {
        $label = function ($one) {
            return self::_pick($one, 'parent') . '.' . self::_pick($one, 'vid');
        };
        if (empty($can['vlans'])) {
            return self::_refuseAll($objects, $label, 'permission');
        }
        $items = [];
        $planned = 0;
        foreach ($objects as $obj) {
            $errors = [];
            foreach (array_keys($obj) as $key) {
                if (!in_array($key, ['parent', 'vid', 'address'], true)) {
                    $errors['*'] = 'unknown_key';
                }
            }
            $input = [];
            foreach (['parent', 'vid', 'address'] as $key) {
                $value = $obj[$key] ?? null;
                if (!is_string($value) && !('vid' === $key && is_int($value))) {
                    $errors[$key] = null === $value ? 'missing' : 'invalid';
                    continue;
                }
                $input[$key] = (string)$value;
            }
            if ([] !== $errors) {
                $items[] = self::_item('refused', $label($obj), [], self::_errors($errors));
                continue;
            }
            $existing = null;
            foreach ($work['vlans'] as $row) {
                if ($row['parent'] === $input['parent']
                    && (string)$row['vid'] === $input['vid']
                    && !in_array((string)$row['state'], NetworkVlans::FINISHED, true)
                ) {
                    $existing = $row;
                    break;
                }
            }
            if (null !== $existing) {
                if ('confirmed' === $existing['state']
                    && 'add' === $existing['action']
                    && $existing['address'] === $input['address']
                ) {
                    $items[] = self::_item('same', $label($obj));
                } else {
                    // Import never changes or removes a VLAN.
                    $items[] = self::_item(
                        'refused',
                        $label($obj),
                        [],
                        [['field' => 'vid', 'code' => 'vlan_exists']]
                    );
                }
                continue;
            }
            $result = $vlanRequest($input, $work['vlans']);
            if ([] !== $result['errors']) {
                $items[] = self::_item(
                    'refused',
                    $label($obj),
                    [],
                    self::_errors($result['errors'])
                );
                continue;
            }
            $items[] = self::_item(
                'add',
                $label($obj),
                [],
                [],
                ['values' => $result['values']]
            );
            // The next VLAN of the document is checked against this one,
            // which is in flight until the daemon applies it.
            $planned--;
            $work['vlans'][] = [
                'id' => $planned,
                'parent' => $input['parent'],
                'vid' => (int)$input['vid'],
                'address' => $input['address'],
                'state' => 'pending',
                'action' => 'add'
            ];
        }
        return $items;
    }
    /**
     * The scopes section.
     *
     * @param array $objects the scope objects
     * @param array $state   preview() $state
     * @param array $can     preview() $can
     * @param array $work    the working rows (scopes, vlans)
     *
     * @return array items
     */
    private static function _scopes(
        array $objects,
        array $state,
        array $can,
        array &$work
    ): array {
        $label = function ($one) {
            $row = [
                'name' => self::_pick($one, 'name'),
                'network' => self::_pick($one, 'network'),
                'prefix' => self::_pick($one, 'prefix')
            ];
            // label() is English, for the audit. The page shows this one.
            return NetworkScopes::hasNetwork($row)
                ? NetworkScopes::label($row)
                : sprintf(_('%s (no network)'), $row['name']);
        };
        if (empty($can['scopes'])) {
            return self::_refuseAll($objects, $label, 'permission');
        }
        $reason = (string)($state['disabled']['scopes'] ?? '');
        if ('' !== $reason) {
            return self::_refuseAll($objects, $label, 'disabled', $reason);
        }
        $profiles = (array)($state['regProfiles'] ?? []);
        $nodes = (array)($state['storageNodes'] ?? []);
        $groups = (array)($state['storageGroups'] ?? []);
        $known = array_merge(
            NetworkScopes::FIELDS,
            ['enabled', 'regProfile', 'storageNodes', 'storageGroup', 'bootFiles']
        );
        // The scopes that a menu entry is limited to, as keys.
        $limiting = [];
        foreach ((array)($state['menuPairs'] ?? []) as $p) {
            $limiting[(int)$p['scopeID']] = true;
        }
        $items = [];
        $seen = [];
        $planned = 0;
        foreach ($objects as $obj) {
            $errors = [];
            foreach (array_keys($obj) as $key) {
                if (!in_array($key, $known, true)) {
                    $errors['*'] = 'unknown_key';
                }
            }
            $input = [];
            foreach (NetworkScopes::FIELDS as $key) {
                if (array_key_exists($key, $obj)) {
                    $input[$key] = $obj[$key];
                }
            }
            $enabled = null;
            if (array_key_exists('enabled', $obj)) {
                if (!is_bool($obj['enabled'])) {
                    $errors['enabled'] = 'invalid';
                } else {
                    $enabled = $obj['enabled'];
                }
            }
            // The boot files switch. An export from an older server has no
            // key: an edit keeps the stored value and an add is off.
            $bootFiles = null;
            if (array_key_exists('bootFiles', $obj)) {
                if (!is_bool($obj['bootFiles'])) {
                    $errors['bootFiles'] = 'invalid';
                } else {
                    $bootFiles = $obj['bootFiles'];
                }
            }
            // The registration profile is a name, never an id.
            $regId = null;
            $regName = '';
            $given = $obj['regProfile'] ?? null;
            if (null !== $given && '' !== $given) {
                if (!is_string($given)) {
                    $errors['regProfile'] = 'invalid';
                } else {
                    $regName = $given;
                    $regId = self::_resolveByName(
                        $given,
                        $profiles,
                        'regProfile',
                        $errors
                    );
                }
            }
            // The site storage nodes are names too. ngmMemberName is a
            // UNIQUE KEY on a utf8mb3_general_ci column, so two names that
            // differ only in case cannot coexist there and the 'ambiguous'
            // arm does not fire. A server whose column was converted to a
            // case-sensitive collation could still reach it. An absent key
            // is an empty list, which means automatic.
            $nodeIds = [];
            $given = $obj['storageNodes'] ?? [];
            if (!is_array($given)) {
                $errors['storageNodes'] = 'invalid';
            } else {
                foreach ($given as $one) {
                    if (!is_string($one)) {
                        $errors['storageNodes'] = 'invalid';
                        break;
                    }
                    $found = self::_resolveByName(
                        $one,
                        $nodes,
                        'storageNodes',
                        $errors
                    );
                    if (null !== $found) {
                        $nodeIds[$found] = $found;
                    }
                }
            }
            $nodeIds = array_values($nodeIds);
            sort($nodeIds);
            // The storage group is a name too. An absent key, null and ''
            // name none, as an absent list does. A node list and a group
            // together is refused: a scope has one site node source.
            $groupId = null;
            $groupName = '';
            $given = $obj['storageGroup'] ?? null;
            if (null !== $given && '' !== $given) {
                if (!is_string($given)) {
                    $errors['storageGroup'] = 'invalid';
                } else {
                    $groupName = $given;
                    $groupId = self::_resolveByName(
                        $given,
                        $groups,
                        'storageGroup',
                        $errors
                    );
                    if ([] !== $nodeIds && !isset($errors['storageGroup'])) {
                        $errors['storageGroup'] = NetworkScopes::SITE_SOURCE_BOTH;
                    }
                }
            }
            $name = is_string($obj['name'] ?? null) ? trim($obj['name']) : '';
            $matched = null;
            if ('' !== $name) {
                if (isset($seen[strtolower($name)])) {
                    $errors['name'] = 'duplicate_in_document';
                }
                $seen[strtolower($name)] = true;
                foreach ($work['scopes'] as $row) {
                    if ($row['id'] > 0 && 0 === strcasecmp($row['name'], $name)) {
                        $matched = $row;
                        break;
                    }
                }
            }
            $others = [];
            foreach ($work['scopes'] as $row) {
                if (null === $matched || $row['id'] !== $matched['id']) {
                    $others[] = $row;
                }
            }
            // A scope is SITE-ONLY (no DHCP data) when this server hands out
            // no addresses, or when the document gives it no range. The
            // first reads only the site fields; the second would otherwise
            // fail validate() on the missing range.
            $site = !empty($state['siteOnly'])
                || (self::_missingOrEmpty($obj, 'rangeStart')
                && self::_missingOrEmpty($obj, 'rangeEnd'));
            if ($site) {
                // An existing scope keeps its DHCP data.
                $result = NetworkScopes::siteSave($obj, $others, $matched);
            } else {
                $result = NetworkScopes::validate(
                    $input,
                    (array)($state['config'] ?? []),
                    $others,
                    (array)($state['interfaces'] ?? []),
                    $work['vlans']
                );
            }
            $errors = $errors + $result['errors'];
            $values = $result['values'] + [
                'regProfileID' => $regId,
                'storageNodeIDs' => $nodeIds,
                'storageGroupID' => $groupId
            ];
            // The rules of a site with no network (#3688), under the names
            // the document uses.
            if ([] === $errors && !NetworkScopes::hasNetwork($values)) {
                // Only a scope with no range may have no network.
                if (!self::_missingOrEmpty($obj, 'rangeStart')
                    || !self::_missingOrEmpty($obj, 'rangeEnd')
                ) {
                    $errors['network'] = 'missing';
                }
                $names = [
                    'regProfileID' => 'regProfile',
                    'storageNodeIDs' => 'storageNodes'
                ];
                $refused = NetworkScopes::noNetworkErrors(
                    $values,
                    $matched,
                    null !== $matched && NetworkScopes::hasNetwork($matched)
                    && isset($limiting[(int)$matched['id']])
                );
                foreach ($refused as $field => $code) {
                    $errors[$names[$field] ?? $field] = $code;
                }
            }
            if ([] !== $errors) {
                $items[] = self::_item('refused', $label($obj), [], self::_errors($errors));
                continue;
            }
            // Only a document that says it carries the switch. The manager
            // treats a missing key as keep (edit) or off (add).
            if (null !== $bootFiles) {
                $values['bootFiles'] = $bootFiles;
            }
            $on = null === $enabled
                ? (null === $matched ? true : (bool)$matched['enabled'])
                : $enabled;
            // A site-only scope hands out nothing: a new one is disabled,
            // and an existing one keeps its flag.
            if ($site) {
                $on = null !== $matched && (bool)$matched['enabled'];
            }
            $row = $values + ['enabled' => $on];
            if (null === $matched) {
                $items[] = self::_item(
                    'add',
                    $label($values),
                    [],
                    [],
                    ['kind' => 'add', 'id' => 0, 'values' => $values,
                        'enabled' => $on, 'enabledChanged' => false]
                );
                $planned--;
                $work['scopes'][] = $row + ['id' => $planned];
                continue;
            }
            $old = [];
            foreach (NetworkScopes::FIELDS as $key) {
                $old[$key] = $matched[$key];
            }
            $new = [];
            foreach (NetworkScopes::FIELDS as $key) {
                $new[$key] = $values[$key];
            }
            // No network shows an empty prefix, not 0.
            $old['prefix'] = $old['prefix'] ?: '';
            $new['prefix'] = $new['prefix'] ?: '';
            $old['regProfile'] = null === $matched['regProfileID']
                ? ''
                : (string)($profiles[(int)$matched['regProfileID']] ?? '');
            $new['regProfile'] = null === $regId
                ? ''
                : (string)($profiles[$regId] ?? $regName);
            // The lists show as names, ascending, as the export writes them.
            $nameList = function (array $ids) use ($nodes) {
                $names = [];
                foreach ($ids as $id) {
                    $names[] = (string)($nodes[(int)$id] ?? '');
                }
                sort($names, SORT_STRING);
                return implode(', ', $names);
            };
            $old['storageNodes'] = $nameList(
                (array)($matched['storageNodeIDs'] ?? [])
            );
            $new['storageNodes'] = $nameList($nodeIds);
            // The group shows as its name, as the export writes it.
            $old['storageGroup'] = (string)($groups[(int)($matched['storageGroupID'] ?? 0)] ?? '');
            $new['storageGroup'] = null === $groupId
                ? ''
                : (string)($groups[$groupId] ?? $groupName);
            $old['enabled'] = $matched['enabled'] ? 'yes' : 'no';
            $new['enabled'] = $on ? 'yes' : 'no';
            $storedBoot = (bool)($matched['bootFiles'] ?? false);
            $old['bootFiles'] = $storedBoot ? 'yes' : 'no';
            $new['bootFiles'] = (null === $bootFiles ? $storedBoot : $bootFiles)
                ? 'yes'
                : 'no';
            $changes = self::_diff($old, $new);
            $items[] = self::_item(
                [] === $changes ? 'same' : 'change',
                $label($values),
                $changes,
                [],
                ['kind' => 'edit', 'id' => (int)$matched['id'],
                    'values' => $values, 'enabled' => $on,
                    'enabledChanged' => $on !== (bool)$matched['enabled']]
            );
            foreach ($work['scopes'] as $i => $one) {
                if ($one['id'] === $matched['id']) {
                    $work['scopes'][$i] = $row + ['id' => $matched['id']];
                }
            }
        }
        return $items;
    }
    /**
     * The reservations section.
     *
     * @param array $objects the reservation objects
     * @param array $state   preview() $state
     * @param array $can     preview() $can
     * @param array $work    the working rows (scopes, reservations)
     *
     * @return array items
     */
    private static function _reservations(
        array $objects,
        array $state,
        array $can,
        array &$work
    ): array {
        $label = function ($one) {
            return trim(
                self::_pick($one, 'family') . ' ' . self::_pick($one, 'client')
                . ' ' . self::_pick($one, 'address')
            );
        };
        if (empty($can['reservations'])) {
            return self::_refuseAll($objects, $label, 'permission');
        }
        $reason = (string)($state['disabled']['reservations'] ?? '');
        if ('' !== $reason) {
            return self::_refuseAll($objects, $label, 'disabled', $reason);
        }
        $known = array_merge(self::RESERVATION_FIELDS, ['enabled']);
        $items = [];
        $seen = [];
        $planned = 0;
        foreach ($objects as $obj) {
            $errors = [];
            foreach (array_keys($obj) as $key) {
                if (!in_array($key, $known, true)) {
                    $errors['*'] = 'unknown_key';
                }
            }
            $input = [];
            foreach (self::RESERVATION_FIELDS as $key) {
                if (array_key_exists($key, $obj)) {
                    $input[$key] = $obj[$key];
                }
            }
            $enabled = null;
            if (array_key_exists('enabled', $obj)) {
                if (!is_bool($obj['enabled'])) {
                    $errors['enabled'] = 'invalid';
                } else {
                    $enabled = $obj['enabled'];
                }
            }
            $family = self::_pick($obj, 'family');
            $client = strtolower(trim(self::_pick($obj, 'client')));
            $matched = null;
            if ('' !== $client) {
                $key = $family . ' ' . $client;
                if (isset($seen[$key])) {
                    $errors['client'] = 'duplicate_in_document';
                }
                $seen[$key] = true;
                foreach ($work['reservations'] as $row) {
                    if ($row['id'] > 0 && $row['family'] === $family
                        && 0 === strcasecmp($row['client'], $client)
                    ) {
                        $matched = $row;
                        break;
                    }
                }
            }
            $others = [];
            foreach ($work['reservations'] as $row) {
                if (null === $matched || $row['id'] !== $matched['id']) {
                    $others[] = $row;
                }
            }
            $enabledScopes = array_values(
                array_filter(
                    $work['scopes'],
                    function ($row) {
                        return !empty($row['enabled']);
                    }
                )
            );
            $result = NetworkReservations::validate(
                $input,
                (array)($state['config'] ?? []),
                $others,
                (array)($state['interfaces'] ?? []),
                $enabledScopes
            );
            $errors = $errors + $result['errors'];
            if ([] !== $errors) {
                $items[] = self::_item(
                    'refused',
                    $label($obj),
                    [],
                    self::_errors($errors),
                    ['detail' => (array)($result['detail'] ?? [])
                        + ['address' => self::_pick($obj, 'address')]]
                );
                continue;
            }
            $values = $result['values'];
            $on = null === $enabled
                ? (null === $matched ? true : (bool)$matched['enabled'])
                : $enabled;
            $row = $values + ['enabled' => $on];
            if (null === $matched) {
                $items[] = self::_item(
                    'add',
                    $label($values),
                    [],
                    [],
                    ['kind' => 'add', 'id' => 0, 'values' => $values,
                        'enabled' => $on, 'enabledChanged' => false]
                );
                $planned--;
                $work['reservations'][] = $row + ['id' => $planned];
                continue;
            }
            $old = [];
            $new = [];
            foreach (['address', 'hostname'] as $key) {
                $old[$key] = $matched[$key];
                $new[$key] = $values[$key];
            }
            $old['enabled'] = $matched['enabled'] ? 'yes' : 'no';
            $new['enabled'] = $on ? 'yes' : 'no';
            $changes = self::_diff($old, $new);
            $items[] = self::_item(
                [] === $changes ? 'same' : 'change',
                $label($values),
                $changes,
                [],
                ['kind' => 'edit', 'id' => (int)$matched['id'],
                    'values' => $values, 'enabled' => $on,
                    'enabledChanged' => $on !== (bool)$matched['enabled']]
            );
            foreach ($work['reservations'] as $i => $one) {
                if ($one['id'] === $matched['id']) {
                    $work['reservations'][$i] = $row + ['id' => $matched['id']];
                }
            }
        }
        return $items;
    }
    /**
     * The menu limits section. A limit is added, never removed: the scopes a
     * menu entry is limited to stay.
     *
     * @param array $objects the limit objects: menu, scope
     * @param array $state   preview() $state
     * @param array $can     preview() $can
     * @param array $work    the working rows (scopes)
     *
     * @return array items
     */
    private static function _menuLimits(
        array $objects,
        array $state,
        array $can,
        array $work
    ): array {
        $label = function ($one) {
            return self::_pick($one, 'menu') . ' / ' . self::_pick($one, 'scope');
        };
        if (empty($can['menuLimits'])) {
            return self::_refuseAll($objects, $label, 'permission');
        }
        $menus = (array)($state['menus'] ?? []);
        $managed = (array)($state['managedMenus'] ?? []);
        $pairs = [];
        $limited = [];
        foreach ((array)($state['menuPairs'] ?? []) as $p) {
            $pairs[(int)$p['menuID'] . ':' . (int)$p['scopeID']] = true;
            $limited[(int)$p['menuID']] = true;
        }
        $items = [];
        $seen = [];
        foreach ($objects as $obj) {
            $errors = [];
            foreach (array_keys($obj) as $key) {
                if (!in_array($key, ['menu', 'scope'], true)) {
                    $errors['*'] = 'unknown_key';
                }
            }
            $menuName = $obj['menu'] ?? null;
            $scopeName = $obj['scope'] ?? null;
            $menuId = 0;
            $scopeId = 0;
            if (!is_string($menuName) || '' === $menuName) {
                $errors['menu'] = null === $menuName ? 'missing' : 'invalid';
            } else {
                $hits = array_keys(
                    array_filter(
                        $menus,
                        function ($name) use ($menuName) {
                            return 0 === strcasecmp((string)$name, $menuName);
                        }
                    )
                );
                if ([] === $hits) {
                    $errors['menu'] = 'missing_reference';
                } elseif (count($hits) > 1) {
                    $errors['menu'] = 'ambiguous';
                } else {
                    $menuId = (int)$hits[0];
                    // A registration profile owns this entry's networks.
                    if (isset($managed[$menuId])) {
                        $errors['menu'] = 'managed';
                    }
                }
            }
            if (!is_string($scopeName) || '' === $scopeName) {
                $errors['scope'] = null === $scopeName ? 'missing' : 'invalid';
            } else {
                foreach ($work['scopes'] as $row) {
                    if (0 === strcasecmp($row['name'], $scopeName)) {
                        $scopeId = (int)$row['id'];
                        // No client is in it, so it limits nothing (#3688).
                        if (!NetworkScopes::hasNetwork($row)) {
                            $errors['scope'] = 'no_network';
                        }
                        break;
                    }
                }
                if (0 === $scopeId) {
                    $errors['scope'] = 'missing_reference';
                }
            }
            if ([] === $errors) {
                $key = $menuId . ':' . $scopeId;
                if (isset($seen[$key])) {
                    $errors['menu'] = 'duplicate_in_document';
                }
                $seen[$key] = true;
            }
            if ([] !== $errors) {
                $items[] = self::_item('refused', $label($obj), [], self::_errors($errors));
                continue;
            }
            // A scope this import adds has a negative working id: it cannot
            // be in a stored pair yet.
            if (isset($pairs[$menuId . ':' . $scopeId])) {
                $items[] = self::_item('same', $label($obj));
                continue;
            }
            $item = self::_item(
                'add',
                $label($obj),
                [],
                [],
                ['menuID' => $menuId, 'scopeName' => $scopeName]
            );
            // An entry with no limit shows on every network. Its first limit
            // hides it on the others.
            if (!isset($limited[$menuId])) {
                $item['notes'] = ['limits_hide_others'];
                $limited[$menuId] = true;
            }
            $items[] = $item;
        }
        return $items;
    }
    /**
     * Writes the Add and Change objects of a preview. It deletes nothing.
     *
     * A write that throws is counted as failed and the import goes on: the
     * objects are independent, and each write is its own page path. The
     * failure names the class of the exception and no more, as a message may
     * hold a value of the database.
     *
     * @param array                 $plan   preview() computed from the text
     *                                      the administrator posted
     * @param NetworkProfileWriter  $writer the writes
     *
     * @return array sections (name => add, change, same, refused, failed:
     *               each a count) and failed (each section, label, error)
     */
    public static function apply(array $plan, NetworkProfileWriter $writer): array
    {
        $result = ['sections' => [], 'failed' => []];
        foreach (self::ORDER as $name) {
            $count = ['add' => 0, 'change' => 0, 'same' => 0, 'refused' => 0, 'failed' => 0];
            foreach ((array)($plan['sections'][$name] ?? []) as $item) {
                if (!in_array($item['status'], ['add', 'change'], true)) {
                    $count[$item['status']]++;
                    continue;
                }
                $op = $item['op'];
                try {
                    switch ($name) {
                        case 'settings':
                            $writer->submitSettings($op['values']);
                            break;
                        case 'vlans':
                            $writer->addVlan($op['values']);
                            break;
                        case 'scopes':
                            if ('add' === $op['kind']) {
                                $writer->addScope($op['values'], $op['enabled']);
                            } else {
                                $writer->editScope(
                                    $op['id'],
                                    $op['values'],
                                    $op['enabled'],
                                    $op['enabledChanged']
                                );
                            }
                            break;
                        case 'reservations':
                            if ('add' === $op['kind']) {
                                $writer->addReservation($op['values'], $op['enabled']);
                            } else {
                                $writer->editReservation(
                                    $op['id'],
                                    $op['values'],
                                    $op['enabled'],
                                    $op['enabledChanged']
                                );
                            }
                            break;
                        default:
                            $writer->addMenuLimit($op['menuID'], $op['scopeName']);
                    }
                    $count[$item['status']]++;
                } catch (\Throwable $e) {
                    $count['failed']++;
                    $result['failed'][] = [
                        'section' => $name,
                        'label' => $item['label'],
                        'error' => (new \ReflectionClass($e))->getName()
                    ];
                }
            }
            $result['sections'][$name] = $count;
        }
        return $result;
    }
}
