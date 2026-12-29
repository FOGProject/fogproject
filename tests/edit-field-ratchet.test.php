<?php
/**
 * Edit inputs declare their column: the ratchet (#2748).
 *
 * A 409 of an edit save names each conflict by the model key. An input that
 * carries data-fog-field="<key>" lets the page find it directly; one with
 * data-fog-no-field is declared as not one model column. This test counts,
 * per page class, the named inputs that carry neither. The count may only go
 * down:
 *
 *   - a count above the record in RECORD fails: a new input needs a
 *     declaration;
 *   - a count below the record fails with "lower the record to N", so the
 *     record falls in the same pull request that converts a page;
 *   - a class at zero stays at zero, and a class recorded at zero fails if
 *     any of its tabs did not render.
 *
 * A RECORD row is [count, mechanism, unrendered tabs]. A change in the
 * mechanism ('edit', 'tabs' or 'scan') or in the set of tabs that did not
 * render fails too. The one allowed move is from scan to render, made by
 * editing the row in the pull request that makes the page render.
 *
 * The class set is derived, not listed: every class in src/Pages whose
 * editPost() calls $this->handleEditPost( (a token scan of the method body,
 * which ignores comments). Such a page applies the edit baseline to every
 * tab, so every tab counts. A class that gains the call is counted at once;
 * it prints "new class: record ..." and needs its row in RECORD.
 *
 * Each class is rendered through its own edit() (every tab pane) with the
 * test harness and no database. A page whose edit() cannot finish (one tab
 * calls exit) is rendered tab by tab; the tab list is printed before any tab
 * runs, so every tab that did not render is named. The states are a blank
 * model and a model with every field set, plus the extra states in
 * ratchetExtraStates() for the conditional branches a page has. The count is
 * the UNION of the distinct (form, name) pairs over the states that
 * rendered. It is a lower bound: a branch no state reaches is not counted.
 * A state that cannot render is printed, with the branches it did not
 * exercise.
 *
 * The markup is parsed with DOMDocument. A named input, select or textarea
 * inside a form counts unless the form's decoded action names another node,
 * or a sub other than edit; such a form is excluded and listed. A form with
 * an empty action is counted and listed. A named control outside any form is
 * listed per class and not counted. A class that cannot be rendered falls
 * back to a scan of its source file for input-emitting helper calls without
 * fogField( or fogNoField( .
 *
 * Server-rendered inputs only. A row that DataTables builds in the browser
 * is not in the markup and is not counted.
 *
 * Two more checks: every data-fog-field value is a key of the page model's
 * $databaseFields (the typo check), and fogField() escapes the key. The
 * scan, the typo check and the record comparison each have a literal
 * fixture below.
 *
 * The behavioral check (post a changed value for one input through the real
 * post handler, and assert the key the model recorded as written is the tag)
 * is per converted page, so it is added with each page slice. The Host check
 * is tests/edit-field-host-db.test.php, against a real database.
 *
 * Host, Image, Ipxe, Printer, Snapin and StorageNode are recorded at zero
 * (StorageNode keeps two unrendered tabs, pinned in RATCHET_UNRENDERED, each
 * checked to draw no input), and a render is a
 * lower bound, so two more guards hold each: the extra states in
 * ratchetExtraStates() reach the conditional branches the fake database
 * allows, and a source scan of the page's edit-tab methods
 * (ratchetPageScan(), planned per page by ratchetScanPlans()) requires every
 * input-emitting call to carry fogField( or fogNoField(, or to be a readonly
 * display outside any form.
 *
 * Two more rules hold every page: an opt-out input must be on the page's
 * pinned list in RATCHET_OPTOUTS (name => reason), where a page has a list;
 * and one input name must carry the same declaration in every copy, inside a
 * form (a tag in one copy and none in another, or two keys, fails).
 *
 * Usage: php tests/edit-field-ratchet.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Base\FOGPage;
use FOG\Items\User;

require_once __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('edit-field-ratchet');
FogTestHarness::fakeDb();

/**
 * The starting rows: [count, mechanism, unrendered tabs].
 *
 * The count is the named inputs, on every tab, in a form that posts to
 * sub=edit, with neither data-fog-field nor data-fog-no-field. Lower a
 * number in the pull request that converts its page; never raise one.
 */
const RECORD = [
    // Bundle 2, Module 4, Site 3, StorageGroup 3, SyncPath 4 and UserGroup 2
    // -> 0 (#2748 slice 4a).
    'Bundle' => [0, 'edit', []],
    // Group 16 -> 8 (#2748 slice 2): its power management form and its site
    // select write another model, so renderSiteTab() and newPMDisplay() opt out.
    // Group 8 -> 0, RegProfile 11 -> 0 and Software 14 -> 0 (slice 4b).
    'Group' => [0, 'edit', []],
    // Host 46 -> 0 (#2748 slice 2).
    'Host' => [0, 'edit', []],
    // The Hardware Models page declares every General input from the start
    // (#2651).
    'HardwareModel' => [0, 'edit', []],
    'HardwareManufacturer' => [0, 'edit', []],
    // Image 13 -> 0, Printer 10 -> 0 and Snapin 20 -> 0 (#2748 slice 3a).
    'Image' => [0, 'edit', []],
    // Ipxe 13 -> 0 and StorageNode 30 -> 0 (#2748 slice 3b). StorageNode keeps
    // its two unrendered tabs: neither holds an input (RATCHET_UNRENDERED).
    'Ipxe' => [0, 'edit', []],
    'Printer' => [0, 'edit', []],
    'RegProfile' => [0, 'edit', []],
    // Role 6 -> 7 -> 0 and User 9 -> 0 (#2748 slice 4c). The 7 is the tasktype[]
    // input, which only a state with an allowed type draws (the 'tasktypes' state).
    'Role' => [0, 'edit', []],
    'Site' => [0, 'edit', []],
    'Snapin' => [0, 'edit', []],
    'Software' => [0, 'edit', []],
    'StorageGroup' => [0, 'edit', []],
    'StorageNode' => [0, 'tabs', ['storagenode-info', 'storagenode-version']],
    'SyncPath' => [0, 'edit', []],
    // UserGroup 3 -> 2 and User 10 -> 9 (#2748 slice 2): renderSiteTab() opts out.
    'UserGroup' => [0, 'edit', []],
    'User' => [0, 'edit', []],
    // The WinPE Boot Media page declares its name and description, and opts
    // out its three file uploads (#2914).
    'Winpe' => [0, 'edit', []],
];

// The pinned opt-out allowlist, RATCHET_OPTOUTS: per page class, each input
// that may carry fogNoField(), with its reason and its `writes` (#2748 slices
// 3a and 4a). It lives in its own file so the per-page database tests read the
// same list.
require_once __DIR__ . '/lib/edit-field-optouts.php';

/**
 * The model a page edits, where the first argument of its handleEditPost()
 * names something else (#2748 slice 3b). The render and the typo check use it.
 */
const RATCHET_MODEL = [
    'Ipxe' => 'PXEMenuOptions'
];

/**
 * The write-only secrets (#2765, #2776), by lower-case model: model keys that
 * a page renders empty and writes only when a value is typed. They are
 * declared (data-fog-field), unlike the other secrets that opt out, and the
 * "a declared key is not a redaction secret" rule excuses them.
 */
const WRITE_ONLY_SECRETS = [
    'storagenode' => ['pass', 'key'],
    'user' => ['token']
];

/**
 * The tabs of a class at zero that a render cannot reach, each with the code
 * that draws it and the reason it holds no input (#2748 slice 3b). A tab is
 * listed here only when its source draws no input at all, which the test
 * checks. [class, method ('' for the whole class file), reason]
 */
const RATCHET_UNRENDERED = [
    'StorageNode' => [
        'storagenode-info' => [
            'FOG\\Pages\\ServerInfo',
            '',
            'prints the server status and draws no input'
        ],
        'storagenode-version' => [
            'FOG\\Pages\\StorageNodeManagement',
            'storagenodeVersion',
            'prints the node versions fetched over HTTP and draws no input'
        ]
    ]
];

if (!extension_loaded('dom')) {
    fwrite(STDERR, "FAIL: ext-dom is not loaded; the ratchet cannot parse a form\n");
    exit(1);
}

// A signed-in user who may do anything: some pages draw a control only for
// a permission.
$user = (new User())->set('id', 3)->set('name', 'ratchet');
foreach (['FOGBase', 'Authorization'] as $cls) {
    FogTestHarness::setStatic($cls, 'FOGUser', $user);
}
FogTestHarness::setStatic('Authorization', '_registry', null);
FogTestHarness::setStatic('Authorization', '_permCache', [3 => ['*']]);

// A storage group answers "who is your master" through this event. The fake
// database has no node, and the snapin form asks.
FogTestHarness::getStatic('FOGBase', 'HookManager')->register(
    'MASTER_STORAGE_NODE',
    function ($arguments) {
        // isValid() wants every required field, so set every field.
        $node = new \FOG\Items\StorageNode();
        $prop = new \ReflectionProperty($node, 'databaseFields');
        $prop->setAccessible(true);
        foreach (array_keys((array)$prop->getValue($node)) as $key) {
            $node->set($key, 1);
        }
        // The snapin form lists the node's files; give it a list so it
        // does not probe the node.
        $node->set('snapinfiles', ['ratchet.sh']);
        $arguments['StorageNode'] = $node;
    }
);
// The host form builds a MACAddress, which logs through FOGCore.
FogTestHarness::setStatic('FOGBase', 'FOGCore', new \FOG\Base\FOGCore());

// Child mode: render one page and print it between two markers. A page that
// calls exit, or dies, is then only a missing end marker in the parent,
// which falls back to the tab-by-tab render or the source scan, rather than
// the end of this test.
if ('--render' === ($argv[1] ?? '')) {
    // A page that exits is the end of this child; the parent reads the markers.
    FogTestHarness::markVerdict();
    echo "\n<!--RATCHET-BEGIN-->";
    echo ratchetRender(
        $argv[2],
        $argv[3],
        '1' === $argv[4],
        $argv[5],
        (array)json_decode($argv[6], true)
    );
    echo "<!--RATCHET-END-->\n";
    FogTestHarness::verdict(0);
}

$t = new FogChecks();

/**
 * The states beyond blank and full, per class: name => [overrides, the
 * branches the state exists to reach].
 *
 * @return array
 */
function ratchetExtraStates()
{
    $fingerprint = implode(':', str_split(strtoupper(hash('sha256', 'ratchet')), 2));
    return [
        'Host' => [
            // Power management rows are a DataTables grid the browser builds,
            // and inventory inputs sit outside any form (both are listed in
            // the scorecard), so this state can only reach the AD domain.
            'ad-domain' => [
                [
                    'useAD' => '1',
                    'ADDomain' => 'example.org'
                ],
                'Active Directory fields with a domain set'
            ],
            // '@settings' seeds the settings cache, not the model.
            'ad-ou-select' => [
                [
                    'useAD' => '1',
                    'ADOU' => 'ou=two,dc=example,dc=com',
                    '@settings' => [
                        'FOG_AD_DEFAULT_OU' => 'ou=one,dc=example,dc=com|ou=two,dc=example,dc=com'
                    ]
                ],
                'the OU as a select, from FOG_AD_DEFAULT_OU with two OUs'
            ],
            'legacy-client-vouch' => [
                ['sec_tok' => 'client-key', 'sec_vouched' => ''],
                'the legacy client panel with a key that waits for approval'
            ],
            'mok-pending' => [
                [
                    'sbstate' => 'on',
                    'sbstatetime' => '2026-01-01 00:00:00',
                    'sbenrollvia' => 'mok-pending',
                    'sbenrollcert' => $fingerprint
                ],
                'Secure Boot with a MokManager enrollment nothing confirmed'
            ],
            'sb-enrolled' => [
                [
                    'sbstate' => 'on',
                    'sbstatetime' => '2026-01-01 00:00:00',
                    'sbenrolled' => '2026-01-01 00:00:00',
                    'sbenrollvia' => 'db',
                    'sbenrollcert' => $fingerprint
                ],
                'Secure Boot fields all set, with the certificate status line'
            ]
        ],
        'Role' => [
            'permissions' => [
                ['permissions' => ['host.view', 'host.edit', 'location.view', '*']],
                'the permission matrix with granted permissions, and one with no box'
            ],
            // The fake database holds no task types, so tasktype[] was never
            // drawn (#2748 slice 4c). A statement that holds the table name
            // answers these rows. Only an allowed type has an input.
            'tasktypes' => [
                [
                    'permissions' => ['tasktype.1'],
                    '@rows' => ['taskTypes' => [['ttID' => 1, 'ttName' => 'Deploy']]]
                ],
                'the Task Types tab with one allowed task type and its hidden input'
            ]
        ],
        'Group' => [
            'members' => [
                ['hosts' => [1, 2]],
                'a group with member hosts'
            ]
        ],
        // Printer draws all four type sections whatever the type, so each
        // state checks that the type select and its sections still agree.
        'Printer' => [
            'type-local' => [['config' => 'Local'], 'a TCP/IP port printer'],
            'type-iprint' => [['config' => 'iPrint'], 'an iPrint printer'],
            'type-network' => [['config' => 'Network'], 'a network printer'],
            'type-cups' => [['config' => 'Cups'], 'a CUPS printer']
        ],
        'Image' => [
            'wim' => [
                ['engine' => 'wim'],
                'a WIM image, which has the WIM Compression select (#3384)'
            ],
            'edition' => [
                ['engine' => 'wim', 'wimSourceID' => 7],
                'an image that uses the WIM file of another image (#3571)'
            ],
            'unprotected' => [
                ['protected' => '0', 'isEnabled' => '0', 'toReplicate' => '0'],
                'an image with every box unchecked'
            ],
            'protected' => [
                ['protected' => '1', 'isEnabled' => '1', 'toReplicate' => '1'],
                'a protected image with every box checked'
            ],
            'os' => [
                ['osID' => 2, 'imageTypeID' => 2, 'archID' => 2],
                'an image with another operating system selected'
            ]
        ],
        // StorageNode renders tab by tab, so each state draws every rendered
        // tab: the General boxes all unchecked (blank) and all checked (full)
        // are the base states, and this state adds the Addresses rows.
        'StorageNode' => [
            'addresses' => [
                [
                    '@rows' => [
                        'nodeAddresses' => [
                            ['naID' => 1, 'naAddress' => '2001:db8::10', 'naFamily' => 6, 'naInterface' => 'eth0']
                        ]
                    ]
                ],
                'the Addresses tab with one stored address and its remove checkbox'
            ],
            'unchecked' => [
                [
                    'isMaster' => 0, 'isEnabled' => 0, 'isGraphEnabled' => 0,
                    'serveHttps' => 0, 'pullHttps' => 0
                ],
                'the General tab with every box unchecked and the other fields set'
            ]
        ],
        // The menu password status line and its Remove button depend on a
        // stored password; the submenu, default and hotkey boxes on the row.
        'Ipxe' => [
            'password-set' => [
                ['@rows' => ['pxeMenuPasswords' => [['pmpMenuID' => 1]]]],
                'the menu password field with a password set'
            ],
            'submenu-default' => [
                ['submenu' => 1, 'default' => 1, 'hotkey' => 1, 'parent' => 2, 'order' => 0],
                'a submenu that is the default and has a hotkey'
            ],
            'plain' => [
                ['submenu' => 0, 'default' => 0, 'hotkey' => 0, 'parent' => 0, 'order' => ''],
                'a top level entry that is not the default and has no hotkey'
            ]
        ],
        'Snapin' => [
            'pack' => [
                ['packtype' => 1, 'os' => 'windows'],
                'a snapin pack that runs on Windows'
            ],
            'reboot' => [
                ['reboot' => 1, 'shutdown' => 0, 'hide' => 1, 'beforeSoftware' => 1],
                'a snapin that reboots, with hidden arguments, before software'
            ],
            'shutdown' => [
                ['reboot' => 0, 'shutdown' => 1, 'protected' => 0, 'isEnabled' => 0],
                'a snapin that shuts down, unprotected and disabled'
            ]
        ]
    ];
}

/**
 * Inputs a render cannot reach under the fake database, per class. Each is
 * printed, and each is covered by the source scan of the page's edit-tab
 * methods (ratchetPageScan) instead.
 */
const RATCHET_UNREACHED = [
    'Host' => [
        'bootTypeExit, efiBootTypeExit (built by the constructor, which the fake'
        . ' database refuses)',
        'rejoin_clear_intent, rejoin_clear_intent_guid, rejoin_retry,'
        . ' rejoin_confirm_target, rejoin_target_guid (drawn from the stored'
        . ' directory operation state, which is read from the database)'
    ],
    'Ipxe' => [
        'ipxe, params, options and the disabled networks select, drawn read-only'
        . ' when a registration profile owns the entry (the owner is read from'
        . ' the database); the same inputs are drawn editable in the other states'
    ]
];

/**
 * The page classes whose $method() calls $this->$callee(, by a token scan of
 * the method body (comments are ignored).
 *
 * @param string $method the method to scan, such as editPost
 * @param string $callee the call to look for, such as handleEditPost
 *
 * @return array short class name (without Management) => the first argument
 *               of the call when it is a string, else ''
 */
function ratchetDerive($method = 'editPost', $callee = 'handleEditPost')
{
    $found = [];
    $files = glob(dirname(__DIR__) . '/packages/web/src/Pages/*Management.php');
    sort($files);
    foreach ($files as $file) {
        $class = basename($file, '.php');
        $ref = 'FOG\\Pages\\' . $class;
        if (!class_exists($ref) || !method_exists($ref, $method)) {
            continue;
        }
        $m = new \ReflectionMethod($ref, $method);
        if ($m->getFileName() !== $file) {
            continue;
        }
        $lines = array_slice(
            file($file),
            $m->getStartLine() - 1,
            $m->getEndLine() - $m->getStartLine() + 1
        );
        $tokens = array_values(array_filter(
            token_get_all('<?php ' . implode('', $lines)),
            function ($tok) {
                return !is_array($tok)
                    || !in_array($tok[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true);
            }
        ));
        for ($i = 0, $n = count($tokens); $i < $n - 5; $i++) {
            if (
                is_array($tokens[$i]) && '$this' === $tokens[$i][1]
                && is_array($tokens[$i + 1]) && T_OBJECT_OPERATOR === $tokens[$i + 1][0]
                && is_array($tokens[$i + 2]) && $callee === $tokens[$i + 2][1]
                && '(' === $tokens[$i + 3]
            ) {
                $model = is_array($tokens[$i + 4])
                    ? trim($tokens[$i + 4][1], '\'"')
                    : '';
                $found[substr($class, 0, -strlen('Management'))] = $model;
                break;
            }
        }
    }
    return $found;
}

/**
 * The input-emitting calls in a piece of PHP source that carry neither
 * fogField( nor fogNoField(.
 *
 * A call is a helper that draws a named control (makeInput and the others in
 * the list), whose own arguments must hold the declaration; or a string
 * literal (single quoted, double quoted with variables, or a heredoc) that
 * holds <input, <select or <textarea.
 *
 * The rule for raw markup, in one sentence: every element the literal opens
 * must carry data-fog-field or data-fog-no-field inside its own tag, except
 * that the last one, while its tag is still open, may instead take a
 * fogField( or fogNoField( call at the literal's own level later in the same
 * expression (before the next , or ;, the closing bracket, or the next
 * literal that opens an element).
 *
 * A readonly display outside any form, which a name that starts with
 * 'inventory-' (or 'pu-', 'other1-', 'other2-', on the Group inventory tab)
 * marks, is skipped. The scan runs on tokens, so a comment that
 * names a helper does not count. A call to adFieldsToDisplay must pass all
 * nine arguments, the last of them true, which tags the host page's AD
 * fields.
 *
 * @param string $php       the source of one method
 * @param array  $passThrough variable names that carry a declaration made by
 *                          the caller (the method is a helper), such as
 *                          '$extra'; one in a call's arguments counts
 *
 * @return array the offending calls, each as 'helper: first 60 chars'
 */
function ratchetEmitterScan($php, array $passThrough = [])
{
    $callees = [
        'makeInput', 'makeTextarea', 'selectForm', 'buildSelectBox',
        'kernelFileSelect', 'hostArchSelector', 'buildExitSelector',
        'getActionSelect'
    ];
    $tokens = array_values(array_filter(
        token_get_all('<?php ' . $php),
        function ($tok) {
            return !is_array($tok)
                || !in_array($tok[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true);
        }
    ));
    // A double-quoted string with variables, or a heredoc, arrives as many
    // tokens. Fold each into one string token, so it is one literal.
    $folded = [];
    for ($k = 0, $count = count($tokens); $k < $count; $k++) {
        $tok = $tokens[$k];
        $close = '"' === $tok ? '"' : (
            is_array($tok) && T_START_HEREDOC === $tok[0] ? T_END_HEREDOC : null
        );
        if (null === $close) {
            $folded[] = $tok;
            continue;
        }
        $str = is_array($tok) ? $tok[1] : '"';
        for ($k++; $k < $count; $k++) {
            $str .= is_array($tokens[$k]) ? $tokens[$k][1] : $tokens[$k];
            if ($tokens[$k] === $close
                || (is_array($tokens[$k]) && $tokens[$k][0] === $close)
            ) {
                break;
            }
        }
        $folded[] = [T_CONSTANT_ENCAPSED_STRING, $str];
    }
    $tokens = $folded;
    $text = function ($tok) {
        return is_array($tok) ? $tok[1] : $tok;
    };
    // Tokens from $from to the end of the call (its parenthesis closed), or
    // of the statement for a string literal.
    $collect = function ($from, $untilSemicolon) use ($tokens, $text) {
        $out = [];
        $depth = 0;
        for ($j = $from, $n = count($tokens); $j < $n; $j++) {
            $s = $text($tokens[$j]);
            $out[] = $s;
            if ('(' === $s || '[' === $s) {
                $depth++;
            } elseif (')' === $s || ']' === $s) {
                $depth--;
                if (!$untilSemicolon && $depth <= 0) {
                    break;
                }
            } elseif (';' === $s && $depth <= 0) {
                break;
            }
        }
        return $out;
    };
    $bad = [];
    for ($i = 0, $n = count($tokens); $i < $n; $i++) {
        $s = $text($tokens[$i]);
        $isCall = is_array($tokens[$i]) && T_STRING === $tokens[$i][0]
            && '(' === ($tokens[$i + 1] ?? null)
            && (!isset($tokens[$i - 1]) || !is_array($tokens[$i - 1]) || T_FUNCTION !== $tokens[$i - 1][0]);
        if ($isCall && 'adFieldsToDisplay' === $s) {
            $call = $collect($i + 1, false);
            $args = 1;
            $depth = 0;
            foreach ($call as $c) {
                if ('(' === $c || '[' === $c) {
                    $depth++;
                } elseif (')' === $c || ']' === $c) {
                    $depth--;
                } elseif (',' === $c && 1 === $depth) {
                    $args++;
                }
            }
            $last = $call[count($call) - 2] ?? '';
            if (9 !== $args || 'true' !== strtolower($last)) {
                $bad[] = 'adFieldsToDisplay: must pass nine arguments, the last true';
            }
            continue;
        }
        $isLiteral = is_array($tokens[$i]) && T_CONSTANT_ENCAPSED_STRING === $tokens[$i][0]
            && 1 === preg_match('/<(?:input|select|textarea)\b/', $s);
        if (!$isCall || !in_array($s, $callees, true)) {
            if (!$isLiteral) {
                continue;
            }
        }
        if ($isLiteral) {
            // One segment per element, from its opener to the next one.
            // Each must declare itself inside its own tag (before its first
            // '>'). Only the last may instead take a call that follows the
            // literal, and only while its tag is still open: a call lands in
            // the last open element and nowhere else.
            $segments = preg_split('/(?=<(?:input|select|textarea)\b)/', $s);
            array_shift($segments);
            $own = static function ($seg) {
                return 1 === preg_match('/^<[^>]*\bdata-fog-(?:no-)?field\b/', $seg);
            };
            $last = array_pop($segments);
            $earlierBare = false;
            foreach ($segments as $seg) {
                if (!$own($seg)) {
                    $earlierBare = true;
                }
            }
            if (!$earlierBare && $own($last)) {
                continue;
            }
            $lastOpen = false === strpos($last, '>');
            // The rest of this expression: to the next , or ; at the
            // literal's own level, the bracket that closes it, or the
            // next literal that opens an element (that one answers for
            // itself, so a tag after it cannot count for this one).
            $call = [];
            $depth = 0;
            // Only a declaration at the literal's own level counts: one
            // inside a later helper call's arguments belongs to that call.
            $topDeclared = false;
            for ($j = $i + 1; $j < $n; $j++) {
                $c = $text($tokens[$j]);
                if (is_array($tokens[$j]) && T_CONSTANT_ENCAPSED_STRING === $tokens[$j][0]
                    && 1 === preg_match('/<(?:input|select|textarea)\b/', $c)
                ) {
                    break;
                }
                if ('(' === $c || '[' === $c) {
                    $depth++;
                } elseif (')' === $c || ']' === $c) {
                    if (--$depth < 0) {
                        break;
                    }
                } elseif ((',' === $c || ';' === $c) && 0 === $depth) {
                    break;
                }
                if (0 === $depth
                    && (in_array($c, ['fogField', 'fogNoField'], true) || in_array($c, $passThrough, true))
                ) {
                    $topDeclared = true;
                }
                $call[] = $c;
            }
            $joined = $s . ' ' . implode(' ', $call);
            if (!$earlierBare && $lastOpen && $topDeclared) {
                continue;
            }
        } else {
            $call = $collect($i + 1, false);
            $joined = implode(' ', $call);
            if (false !== strpos($joined, 'fogField') || false !== strpos($joined, 'fogNoField')) {
                continue;
            }
            foreach ($passThrough as $var) {
                if (in_array($var, $call, true)) {
                    continue 2;
                }
            }
        }
        // A readonly display outside any form: makeInput( 'class', 'inventory-...
        // (the Group inventory tab also names three of them 'pu-N', 'other1-N'
        // and 'other2-N', one set per member host). Those three are skipped
        // only in the readonly shape the inventory tab uses: an empty $extra
        // (argument 11) followed by readonly true (argument 12). A trailing
        // true alone is not enough -- in a 7-argument call it is `required`,
        // on a writable input -- so such a call is still scanned.
        // 'inventory-' is skipped as it always was.
        if ($isCall && (
            1 === preg_match('/^\( (?:\'[^\']*\'|"[^"]*") , [\'"]inventory-/', $joined)
            || 1 === preg_match(
                '/^\( (?:\'[^\']*\'|"[^"]*") , [\'"](?:pu|other1|other2)-.*, (?:\'\'|"") , true \)$/s',
                $joined
            )
        )) {
            continue;
        }
        $bad[] = ($isLiteral ? 'raw markup' : $s) . ': '
            . substr(preg_replace('/\s+/', ' ', $joined), 0, 60);
    }
    return $bad;
}

/**
 * The offending calls in the host edit-tab methods.
 *
 * The roots are edit(), the constructor (which builds the two exit
 * selectors) and rejoinCandidateHtml(). From each, the scan follows every $this->x(, self::x( and
 * static::x( that resolves to a method HostManagement declares, and to the
 * four helpers in $helpers, which the host tabs draw through. Nothing but the
 * roots is named by hand. A method that is reached and is not an edit tab is
 * excluded by name in $notTabs, with its reason.
 *
 * @param array $roots    the methods to start from
 * @param array $notTabs  method name pattern => reason, not edit tabs
 * @param array $helpers  shared helper method => the variables that carry a
 *                        declaration the caller made
 * @param string $class   the page class (a fixture class in this test's own
 *                        fixtures)
 *
 * @return array methods (the set scanned), skipped (name => reason) and bad
 *               (method name => offending calls, only methods with any)
 */
function ratchetPageScan(
    // rejoinCandidateHtml draws the confirm block that the Inspect button
    // fetches (hostADInspectPost) and the AD form then holds; no tab calls it.
    array $roots = ['edit', '__construct', 'rejoinCandidateHtml'],
    array $notTabs = [
        '/^(?:add|addModal|_addFields|addPost)$/' => 'the create form, not an edit tab',
        '/^massEdit/' => 'the host mass edit, not an edit tab'
    ],
    array $helpers = [
        'adFieldsToDisplay' => ['$declare'],
        'newPMDisplay' => ['$noField'],
        'renderSiteTab' => [],
        'hostArchSelector' => ['$extra'],
        '_siteScopeSelect' => ['$extra']
    ],
    $class = 'FOG\\Pages\\HostManagement'
) {
    $ref = new \ReflectionClass($class);
    $sourceOf = function ($name) use ($ref) {
        $m = $ref->getMethod($name);
        return implode('', array_slice(
            file($m->getFileName()),
            $m->getStartLine() - 1,
            $m->getEndLine() - $m->getStartLine() + 1
        ));
    };
    $queue = $roots;
    $methods = [];
    $skipped = [];
    $out = [];
    while ($queue) {
        $name = array_shift($queue);
        if (isset($methods[$name]) || isset($skipped[$name])) {
            continue;
        }
        foreach ($notTabs as $pattern => $reason) {
            if (preg_match($pattern, $name)) {
                $skipped[$name] = $reason;
                continue 2;
            }
        }
        $source = $sourceOf($name);
        $methods[$name] = true;
        $bad = ratchetEmitterScan($source, $helpers[$name] ?? []);
        if ($bad) {
            $out[$name] = $bad;
        }
        preg_match_all('/(?:\$this->|self::|static::)(\w+)\(/', $source, $m);
        foreach (array_unique($m[1]) as $callee) {
            if (!$ref->hasMethod($callee)) {
                continue;
            }
            if (isset($helpers[$callee])
                || $ref->getMethod($callee)->getDeclaringClass()->getName() === $ref->getName()
            ) {
                $queue[] = $callee;
            }
        }
    }
    return ['methods' => array_keys($methods), 'skipped' => $skipped, 'bad' => $out];
}

/**
 * The source-scan plan per converted page: the arguments of ratchetPageScan()
 * and the methods the scan must have reached (so a plan that silently scans
 * nothing fails).
 *
 * @return array short class name => [scan arguments, methods that must be scanned]
 */
function ratchetScanPlans()
{
    return [
        'Host' => [
            [],
            ['__construct', 'hostGeneral', 'hostAD', 'hostMacaddress', 'hostPrinters',
                'hostSoftware', 'hostModules', 'hostPowermanagement', 'hostInventory',
                '_enforceControl', '_softwareLevelCard', '_legacyClientVouchPanel',
                'rejoinCandidateHtml', 'hostArchSelector', 'adFieldsToDisplay',
                'newPMDisplay', 'renderSiteTab', '_siteScopeSelect']
        ],
        // The create forms share _printerFormSections(); the edit call
        // passes $edit, which the helper turns into $f and $none.
        'Printer' => [
            [
                ['edit'],
                ['/^(?:add|addModal|addPost)$/' => 'the create form, not an edit tab'],
                ['_printerFormSections' => ['$f', '$none']],
                'FOG\\Pages\\PrinterManagement'
            ],
            ['edit', 'printerGeneral', '_printerFormSections', 'printerHosts']
        ],
        'Image' => [
            [
                ['edit'],
                [
                    '/^(?:add|addModal|_addFields|addPost)$/' => 'the create form, not an edit tab',
                    '/^(?:_bootPinModal|_bootPinModeFields)$/' => 'the Boot PIN modal: its inputs'
                        . ' have no name, and the tab holds no form',
                    '/^_wimEditions$/' => 'the WIM File tab: its input posts to'
                        . ' sub=createwimedition, and the tab holds no form'
                ],
                ['_wimCompressSelect' => ['$extra'], '_cleanBootEntriesSelect' => ['$extra']],
                'FOG\\Pages\\ImageManagement'
            ],
            ['edit', 'imageGeneral', 'imageHosts', 'imageStoragegroups', 'imageIntegrity',
                'imageBootPin', 'imageInformation']
        ],
        'Snapin' => [
            [
                ['edit'],
                ['/^(?:add|addModal|_addFields|addPost)$/' => 'the create form, not an edit tab'],
                ['_osSelect' => ['$extra'], '_argTypesSelect' => ['$extra']],
                'FOG\\Pages\\SnapinManagement'
            ],
            ['edit', 'snapinGeneral', '_snapinFileOptions', '_osSelect', '_argTypesSelect',
                'snapinHosts', 'snapinStoragegroups']
        ],
        // The edit tabs are drawn by the tab methods edit() names; the
        // create form (_addFields) has its own inputs. The two unrendered
        // tabs are scanned too: storagenodeVersion is a method of the page.
        'StorageNode' => [
            [
                ['edit'],
                ['/^(?:add|addModal|_addFields|addPost)$/' => 'the create form, not an edit tab'],
                [],
                'FOG\\Pages\\StorageNodeManagement'
            ],
            ['edit', 'storagenodeGeneral', 'storagenodeAddresses', 'storagenodeVersion']
        ],
        // The create form shares _orderInput, _submenuFields and
        // _passwordFields with the edit form; only the edit call passes the
        // declaration, as $extra or $edit (which becomes the two tags).
        'Ipxe' => [
            [
                ['edit'],
                ['/^(?:add|addModal|_addFields|addPost)$/' => 'the create form, not an edit tab'],
                [
                    '_orderInput' => ['$extra'],
                    '_passwordFields' => ['$extra'],
                    '_submenuFields' => ['$submenuTag', '$parentTag'],
                    '_winpeFields' => ['$winpeTag']
                ],
                'FOG\\Pages\\IpxeManagement'
            ],
            ['edit', 'ipxeGeneral', '_orderInput', '_passwordFields', '_submenuFields',
                '_winpeFields', '_networkFields']
        ],
        // Slice 4a. The five pages whose General tab is one method have no
        // helper to follow; Bundle's General tab and its create form share
        // _fieldsFor(), and only the edit call passes $edit (which becomes $f).
        'Bundle' => [
            [
                ['edit'],
                ['/^(?:add|addModal|_addFields|addPost)$/' => 'the create form, not an edit tab'],
                ['_fieldsFor' => ['$f']],
                'FOG\\Pages\\BundleManagement'
            ],
            ['edit', 'bundleGeneral', '_fieldsFor']
        ],
        'Site' => [
            [
                ['edit'],
                ['/^(?:add|addModal|_addFields|addPost)$/' => 'the create form, not an edit tab'],
                [],
                'FOG\\Pages\\SiteManagement'
            ],
            ['edit', 'siteGeneral']
        ],
        'StorageGroup' => [
            [
                ['edit'],
                ['/^(?:add|addModal|_addFields|addPost)$/' => 'the create form, not an edit tab'],
                [],
                'FOG\\Pages\\StorageGroupManagement'
            ],
            ['edit', 'storagegroupGeneral']
        ],
        'SyncPath' => [
            [
                ['edit'],
                ['/^(?:add|addModal|_addFields|addPost)$/' => 'the create form, not an edit tab'],
                [],
                'FOG\\Pages\\SyncPathManagement'
            ],
            ['edit', 'syncpathGeneral']
        ],
        'UserGroup' => [
            [
                ['edit'],
                ['/^(?:add|addModal|_addFields|addPost)$/' => 'the create form, not an edit tab'],
                [],
                'FOG\\Pages\\UserGroupManagement'
            ],
            ['edit', 'usergroupGeneral']
        ],
        // Slice 4b. Group's create form has its own _addFields(); the power
        // tab draws through newPMDisplay(), whose $noField carries the
        // opt-out for both forms. RegProfile and Software share _fields() and
        // _fieldsFor() with the create form; only the edit call passes the
        // declaration ($isNew false, $edit true).
        'Group' => [
            [
                ['edit'],
                ['/^(?:add|addModal|_addFields|addPost)$/' => 'the create form, not an edit tab'],
                ['newPMDisplay' => ['$noField'], 'renderSiteTab' => []],
                'FOG\\Pages\\GroupManagement'
            ],
            ['edit', 'groupGeneral', 'groupPowermanagement', 'newPMDisplay']
        ],
        'RegProfile' => [
            [
                ['edit'],
                ['/^(?:add|addModal|_addFields|addPost)$/' => 'the create form, not an edit tab'],
                ['_fields' => []],
                'FOG\\Pages\\RegProfileManagement'
            ],
            ['edit', 'regprofileGeneral', '_fields']
        ],
        'Software' => [
            [
                ['edit'],
                ['/^(?:add|addModal|_addFields|addPost)$/' => 'the create form, not an edit tab'],
                ['_fieldsFor' => [], '_snapinSelect' => ['$extra']],
                'FOG\\Pages\\SoftwareManagement'
            ],
            ['edit', 'softwareGeneral', '_fieldsFor', '_snapinSelect']
        ],
        // Slice 4c. Role's General tab and its create form share
        // _networksInput(); only the edit call passes $extra. The Permissions
        // and Task Types tabs draw their own inputs, which all opt out.
        'Role' => [
            [
                ['edit'],
                ['/^(?:add|addModal|_addFields|addPost)$/' => 'the create form, not an edit tab'],
                ['_networksInput' => ['$extra']],
                'FOG\\Pages\\RoleManagement'
            ],
            ['edit', 'roleGeneral', 'rolePermission', 'roleTaskType', '_networksInput']
        ],
        // User's tabs are each one method, and share nothing with the create
        // form (it has its own _addFields()).
        'User' => [
            [
                ['edit'],
                [
                    '/^(?:add|addModal|_addFields|addPost)$/' => 'the create form, not an edit tab',
                    '/^_user(?:BearerTokens|OAuthClients)$/' => 'the Bearer token and OAuth'
                        . ' client cards: their inputs sit in a modal outside any form and'
                        . ' post to the token endpoints, not sub=edit'
                ],
                [],
                'FOG\\Pages\\UserManagement'
            ],
            ['edit', 'userGeneral', 'userChangePW', 'userAPI']
        ]
    ];
}

/**
 * Parse an HTML fragment.
 *
 * @param string $html the markup
 *
 * @return \DOMDocument
 */
function ratchetParse($html)
{
    $doc = new \DOMDocument();
    $prev = libxml_use_internal_errors(true);
    $doc->loadHTML(
        '<?xml encoding="utf-8"?><body>' . $html . '</body>',
        LIBXML_NOERROR | LIBXML_NOWARNING
    );
    libxml_clear_errors();
    libxml_use_internal_errors($prev);
    return $doc;
}

/**
 * Is a node inside a form?
 *
 * @param \DOMNode $el the node
 *
 * @return bool
 */
function ratchetInForm(\DOMNode $el)
{
    for ($p = $el->parentNode; null !== $p; $p = $p->parentNode) {
        if ('form' === $p->nodeName) {
            return true;
        }
    }
    return false;
}

/**
 * The named form controls of a page, split by declaration.
 *
 * The unit is a distinct (form, name) pair: a radio set, or a name[] row
 * set, is one. A pair is untagged when any of its elements carries neither
 * attribute. A pair is keyed by the form's id and action, so the same pair
 * in two renders of a page is one pair.
 *
 * The filter fails closed. Only a form whose decoded action names a
 * different node, or a sub other than edit, is excluded. A form with an
 * empty or missing action is counted, and listed in 'noAction'.
 *
 * Excluded elements: submit and button inputs, and the fog_base baseline the
 * page script adds. A named control outside any form is listed in 'outside'.
 *
 * @param string $html the markup
 * @param string $node the page's own node
 *
 * @return array untagged (pair keys), declared (keys), optOut, noAction,
 *               excluded (form action => names), outside (names) and mixed
 *               (a name that carries different declarations in one form)
 */
function ratchetScan($html, $node)
{
    $doc = ratchetParse($html);
    $untagged = [];
    $declared = [];
    $optOut = [];
    $noAction = [];
    $excluded = [];
    $outside = [];
    $mixed = [];
    foreach ($doc->getElementsByTagName('form') as $form) {
        $action = html_entity_decode($form->getAttribute('action'));
        $q = [];
        parse_str((string)parse_url($action, PHP_URL_QUERY), $q);
        $elsewhere = (isset($q['node']) && $q['node'] !== $node)
            || (isset($q['sub']) && 'edit' !== $q['sub']);
        $formKey = $form->getAttribute('id') . '@' . $action;
        $pairs = [];
        // Every distinct declaration one name carries in this form.
        $sigs = [];
        foreach (['input', 'select', 'textarea'] as $tag) {
            foreach ($form->getElementsByTagName($tag) as $el) {
                $name = $el->getAttribute('name');
                if ('' === $name || 'fog_base' === $name) {
                    continue;
                }
                $type = strtolower($el->getAttribute('type'));
                if ('input' === $tag && in_array($type, ['submit', 'button'], true)) {
                    continue;
                }
                $kind = $el->hasAttribute('data-fog-no-field') ? 'no'
                    : ($el->hasAttribute('data-fog-field') ? 'yes' : 'none');
                $sigs[$name][$kind . ':' . (
                    'yes' === $kind ? $el->getAttribute('data-fog-field') : ''
                )] = true;
                // One bare element makes the pair untagged.
                if (!isset($pairs[$name]) || 'none' === $kind) {
                    $pairs[$name] = [$kind, $el->getAttribute('data-fog-field')];
                }
            }
        }
        if (!$elsewhere) {
            // One name, two declarations: two different keys, or a tag in
            // one copy and none (or an opt-out) in another. A repeated name
            // (Printer's type sections, a radio set) must say the same thing
            // in every copy.
            foreach ($sigs as $name => $set) {
                if (count($set) > 1) {
                    $mixed[] = $formKey . '|' . $name . ': '
                        . implode(' vs ', array_keys($set));
                }
            }
        }
        if ($elsewhere) {
            $excluded[$action] = array_merge(
                $excluded[$action] ?? [],
                array_keys($pairs)
            );
            continue;
        }
        if ('' === trim($action)) {
            $noAction = array_merge($noAction, array_keys($pairs));
        }
        foreach ($pairs as $name => $p) {
            if ('no' === $p[0]) {
                $optOut[] = $name;
            } elseif ('yes' === $p[0]) {
                $declared[] = $p[1];
            } else {
                $untagged[] = $formKey . '|' . $name;
            }
        }
    }
    foreach (['input', 'select', 'textarea'] as $tag) {
        foreach ($doc->getElementsByTagName($tag) as $el) {
            $type = strtolower($el->getAttribute('type'));
            if ('' !== $el->getAttribute('name') && !ratchetInForm($el)
                && !('input' === $tag && in_array($type, ['submit', 'button'], true))
            ) {
                $outside[] = $el->getAttribute('name');
            }
        }
    }
    return [
        'untagged' => $untagged,
        'declared' => $declared,
        'optOut' => $optOut,
        'noAction' => $noAction,
        'excluded' => $excluded,
        'outside' => array_values(array_unique($outside)),
        'mixed' => $mixed
    ];
}

/**
 * The declared keys that are not a key of the model.
 *
 * @param array $declared the data-fog-field values
 * @param array $keys     the model's $databaseFields
 *
 * @return array
 */
function ratchetTypoMisses(array $declared, array $keys)
{
    $misses = [];
    foreach (array_unique($declared) as $key) {
        if (!array_key_exists($key, $keys)) {
            $misses[] = $key;
        }
    }
    return $misses;
}

/**
 * The opt-out input names that are not on a page's allowlist.
 *
 * @param array $optOut the opt-out names a render found
 * @param array $allow  name => reason, the page's pinned list
 *
 * @return array
 */
function ratchetOptOutMisses(array $optOut, array $allow)
{
    return array_values(array_diff(array_unique($optOut), array_keys($allow)));
}

/**
 * Compare a class's measured row with its record.
 *
 * @param int    $count      the measured count
 * @param string $mechanism  'edit', 'tabs' or 'scan'
 * @param array  $unrendered the tab ids that did not render
 * @param array  $record     [count, mechanism, unrendered tabs]
 * @param array  $pinned     tab ids a class at zero may leave unrendered,
 *                           because each holds no input (RATCHET_UNRENDERED)
 *
 * @return array the failure messages, empty when the row matches
 */
function ratchetVerdict($count, $mechanism, array $unrendered, array $record, array $pinned = [])
{
    $out = [];
    sort($unrendered);
    $want = $record[2];
    sort($want);
    if ($count > $record[0]) {
        $out[] = "$count edit input(s) without data-fog-field or"
            . " data-fog-no-field, the record is $record[0]";
    } elseif ($count < $record[0]) {
        $out[] = "lower the record to $count";
    }
    if ($mechanism !== $record[1]) {
        $out[] = "the mechanism is '$mechanism', the record says '$record[1]'";
    }
    if ($unrendered !== $want) {
        $out[] = 'the tabs that did not render are [' . implode(',', $unrendered)
            . '], the record says [' . implode(',', $want) . ']';
    }
    if (0 === $record[0] && (array_diff($unrendered, $pinned) || 'scan' === $mechanism)) {
        $out[] = 'a class at zero must render every tab';
    }
    return $out;
}

/**
 * Does a piece of PHP source draw a named control?
 *
 * Used for a tab a class at zero leaves unrendered: its source must draw no
 * input, select or textarea, by a helper or by raw markup.
 *
 * @param string $php the source
 *
 * @return bool
 */
function ratchetDrawsInput($php)
{
    return 1 === preg_match(
        '/\b(?:makeInput|makeTextarea|selectForm|buildSelectBox|kernelFileSelect'
        . '|hostArchSelector|buildExitSelector|getActionSelect)\s*\(|<(?:input|select|textarea)\b/',
        $php
    );
}

/**
 * The source of a method, or of a whole class file.
 *
 * @param string $class  the class name
 * @param string $method the method, or '' for the whole file
 *
 * @return string
 */
function ratchetSourceOfTab($class, $method)
{
    $ref = new \ReflectionClass($class);
    if ('' === $method) {
        return (string)file_get_contents($ref->getFileName());
    }
    $m = $ref->getMethod($method);
    return implode('', array_slice(
        file($m->getFileName()),
        $m->getStartLine() - 1,
        $m->getEndLine() - $m->getStartLine() + 1
    ));
}

/**
 * Print the id list of the tabs first, then each tab pane, one marked block
 * per tab.
 *
 * A tab that throws is marked failed and the next one still renders: some
 * tabs read a live server, which the harness has not got. Printed as it
 * goes, so a tab that calls exit leaves the earlier tabs behind it, and the
 * list names the tabs that never ran.
 *
 * @param array $tabData the page's tab list, as renderEditTabs() takes it
 *
 * @return void
 */
function ratchetTabs(array $tabData)
{
    $flat = [];
    foreach ($tabData as $entry) {
        if (isset($entry['tabs']['tabData'])) {
            foreach ($entry['tabs']['tabData'] as $tab) {
                $flat[] = $tab;
            }
        } else {
            $flat[] = $entry;
        }
    }
    $ids = [];
    foreach ($flat as $tab) {
        $ids[] = $tab['id'];
    }
    echo '<!--RATCHET-TABS ' . implode(',', $ids) . '-->';
    foreach ($flat as $tab) {
        echo '<!--RATCHET-TAB ' . $tab['id'] . '-->';
        ob_start();
        try {
            if (is_callable($tab['generator'])) {
                $tab['generator']();
            }
            echo ob_get_clean();
            echo '<!--RATCHET-TABEND-->';
        } catch (\Throwable $e) {
            ob_end_clean();
            echo '<!--RATCHET-FAIL ' . $tab['id'] . ': '
                . str_replace('-->', '', $e->getMessage()) . '-->';
        }
    }
}

/**
 * Render one edit page, every tab.
 *
 * @param string $class     the short class name
 * @param string $model     the model name
 * @param bool   $full      set every model field before rendering
 * @param string $mode      'edit' or 'tabs'
 * @param array  $overrides key => value, set after the fields
 *
 * @return string the markup
 */
function ratchetRender($class, $model, $full, $mode = 'edit', array $overrides = [])
{
    $node = strtolower($class);
    $GLOBALS['node'] = $node;
    $GLOBALS['sub'] = 'edit';
    // 'edit' runs the page's own edit(). 'tabs' replaces renderEditTabs()
    // with a tab-by-tab renderer, for a page whose edit() cannot finish.
    $pageClass = 'FOG\\Pages\\' . $class . 'Management';
    $sub = 'RatchetPage' . $class;
    if ('edit' === $mode) {
        $sub = $pageClass;
    } elseif (!class_exists($sub, false)) {
        eval(
            'class ' . $sub . ' extends \\' . $pageClass . ' {'
            . ' protected function renderEditTabs(array $tabData, $obj = -1)'
            . ' { ratchetTabs($tabData); } }'
        );
    }
    $page = (new \ReflectionClass($sub))->newInstanceWithoutConstructor();
    // '@settings' is not a model key: it seeds the settings cache, for a
    // state that depends on a global setting.
    $cache = [];
    foreach ((array)($overrides['@settings'] ?? []) as $name => $value) {
        $cache[$name] = ['value' => $value, 'ts' => time()];
    }
    unset($overrides['@settings']);
    if ($cache) {
        FogTestHarness::setStatic('FOGBase', '_settingsCache', $cache);
    }
    // '@rows' is not a model key either: a statement that holds the table
    // name answers these rows, for a state that depends on stored rows (the
    // iPXE menu password, a node's extra addresses).
    $rows = (array)($overrides['@rows'] ?? []);
    unset($overrides['@rows']);
    // The Storage Pools tab loads the node again, through StoragePools.
    $stored = 'StorageNode' !== $class ? [] : [
        'ngmID' => 1, 'ngmMemberName' => 'node', 'ngmHostname' => '192.0.2.1', 'ngmGroupID' => 1,
        'ngmRootPath' => '/images', 'ngmFTPPath' => '/images', 'ngmUser' => 'fogproject', 'ngmPass' => 'x'
    ];
    if ($rows || $stored) {
        FogTestHarness::getStatic('FOGBase', 'DB')->responder = function ($sql) use ($rows, $stored) {
            if ($stored && 1 === preg_match('/ FROM `nfsGroupMembers` .* WHERE `ngmID`=:/s', $sql)) {
                return $stored;
            }
            foreach ($rows as $table => $answer) {
                if (false !== strpos($sql, '`' . $table . '`')) {
                    return $answer;
                }
            }
            return null;
        };
    }
    // Not run: the host page builds its two boot exit selectors in its
    // constructor, which refuses the fake database's host and exits. So this
    // render does not draw bootTypeExit and efiBootTypeExit. The source scan
    // of the constructor (ratchetPageScan) and tests/edit-field-host-db.test.php,
    // which runs the real constructor, guard them.
    $obj = ratchetModel($model, $full, $overrides);
    $ref = new \ReflectionProperty('FOG\\Base\\FOGPage', 'obj');
    $ref->setAccessible(true);
    $ref->setValue($page, $obj);
    ob_start();
    try {
        $page->edit();
    } finally {
        $out = ob_get_clean();
    }
    return $out;
}

/**
 * Render one edit page in a child process.
 *
 * @param string $class     the short class name
 * @param string $model     the model name
 * @param bool   $full      set every model field before rendering
 * @param string $mode      'edit' or 'tabs'
 * @param array  $overrides key => value, set after the fields
 *
 * @throws \RuntimeException when the page did not finish rendering
 *
 * @return array html (the markup), done (tab ids), listed (every tab id, in
 *               tabs mode), failed (tab id => reason)
 */
function ratchetRenderChild($class, $model, $full, $mode, array $overrides = [])
{
    // stderr goes to a file, so a chatty child cannot fill a pipe while the
    // parent reads stdout.
    $errFile = tempnam(sys_get_temp_dir(), 'ratchet-err-');
    $proc = proc_open(
        [
            PHP_BINARY, __FILE__, '--render', $class, $model,
            $full ? '1' : '0', $mode, json_encode($overrides)
        ],
        [1 => ['pipe', 'w'], 2 => ['file', $errFile, 'w']],
        $pipes
    );
    if (!is_resource($proc)) {
        @unlink($errFile);
        throw new \RuntimeException('cannot start a child php');
    }
    $out = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    proc_close($proc);
    $err = (string)file_get_contents($errFile);
    @unlink($errFile);
    $last = trim((string)strrchr(trim($err), "\n"));
    if ('edit' === $mode) {
        $b = strpos($out, '<!--RATCHET-BEGIN-->');
        $e = strrpos($out, '<!--RATCHET-END-->');
        if (false === $b || false === $e) {
            throw new \RuntimeException(
                'edit() did not finish'
                . ('' !== $last ? ': ' . substr($last, 0, 100) : '')
            );
        }
        $b += strlen('<!--RATCHET-BEGIN-->');
        return [
            'html' => substr($out, $b, $e - $b),
            'done' => [],
            'listed' => [],
            'failed' => []
        ];
    }
    // Tabs that finished, tabs that threw, and a tab that began and never
    // ended (the page called exit, or died).
    $html = '';
    $done = [];
    $failed = [];
    $listed = [];
    if (preg_match('/<!--RATCHET-TABS ([^>]*)-->/', $out, $m)) {
        $listed = '' === $m[1] ? [] : explode(',', $m[1]);
    }
    preg_match_all(
        '/<!--RATCHET-TAB ([^ ]+)-->(.*?)<!--RATCHET-TABEND-->/s',
        $out,
        $m,
        PREG_SET_ORDER
    );
    foreach ($m as $tab) {
        $done[$tab[1]] = true;
        $html .= $tab[2];
    }
    preg_match_all('/<!--RATCHET-FAIL ([^ :]+): (.*?)-->/s', $out, $m, PREG_SET_ORDER);
    foreach ($m as $tab) {
        $failed[$tab[1]] = substr($tab[2], 0, 80);
    }
    if (!$done) {
        throw new \RuntimeException(
            'no tab finished rendering'
            . ('' !== $last ? ': ' . substr($last, 0, 100) : '')
        );
    }
    return [
        'html' => $html,
        'done' => array_keys($done),
        'listed' => $listed,
        'failed' => $failed
    ];
}

/**
 * The model a page edits.
 *
 * @param string $model     the model name
 * @param bool   $full      set every field to a non-empty value
 * @param array  $overrides key => value, set after the fields
 *
 * @return object
 */
function ratchetModel($model, $full, array $overrides = [])
{
    $cls = 'FOG\\Items\\' . $model;
    $obj = new $cls();
    // Every field holds a value, as on a loaded row: empty in the blank
    // state, set in the full one.
    foreach (ratchetKeys($model) as $key => $column) {
        if (!$full) {
            $obj->set($key, '');
        } else {
            // A date field the page formats must hold a real date.
            $obj->set(
                $key,
                preg_match('/date|time|seen|created|deploy|checkin|enrolled/i', $key . $column) ?
                '2026-01-01 00:00:00' :
                '1'
            );
        }
    }
    // A related object a page reads before any tab renders. A model with no
    // database row answers these with a string, and the page then calls a
    // method on a string.
    $related = [
        'Host' => ['imagename' => 'Image', 'inventory' => 'Inventory'],
        'Image' => [
            'os' => 'OS',
            'imagetype' => 'ImageType',
            'arch' => 'Architecture'
        ]
    ];
    foreach ($related[$model] ?? [] as $key => $name) {
        $relCls = 'FOG\\Items\\' . $name;
        $obj->set($key, new $relCls());
    }
    // An id, so the tab forms carry their real sub=edit action.
    $obj->set('id', 1);
    // A full image is not an edition of another one (#3571). The page of an
    // edition draws four inputs only, and has a state of its own.
    if ('Image' === $model) {
        $obj->set('wimSourceID', '');
    }
    // A found object, as a real edit page has: the page then emits the edit
    // baseline (fog-edit-base).
    $found = new \ReflectionProperty('FOG\\Base\\FOGController', 'found');
    $found->setAccessible(true);
    $found->setValue($obj, true);
    // What a loaded row leaves behind: the baseline hashes these values.
    $data = new \ReflectionProperty('FOG\\Base\\FOGController', 'data');
    $data->setAccessible(true);
    $original = new \ReflectionProperty('FOG\\Base\\FOGController', 'original');
    $original->setAccessible(true);
    $original->setValue($obj, $data->getValue($obj));
    foreach ($overrides as $key => $value) {
        $obj->set($key, $value);
    }
    return $obj;
}

/**
 * The $databaseFields of a model.
 *
 * @param string $model the model name
 *
 * @return array friendly key => column
 */
function ratchetKeys($model)
{
    $cls = 'FOG\\Items\\' . $model;
    $prop = new \ReflectionProperty($cls, 'databaseFields');
    $prop->setAccessible(true);
    return (array)$prop->getValue(new $cls());
}

/**
 * The source-scan fallback: input-emitting calls in the page's file that
 * name neither fogField( nor fogNoField(.
 *
 * @param string $class the short class name
 *
 * @return int
 */
function ratchetSourceCount($class)
{
    $body = file_get_contents(
        (new \ReflectionClass('FOG\\Pages\\' . $class . 'Management'))
            ->getFileName()
    );
    $emit = preg_match_all(
        '/\b(?:makeInput|makeTextarea|selectForm|buildSelectBox|kernelFileSelect'
        . '|hostArchSelector)\s*\(|<(?:input|select|textarea)\b/',
        $body
    );
    $tagged = preg_match_all('/\bfog(?:No)?Field\s*\(|data-fog-(?:no-)?field/', $body);
    return max(0, $emit - $tagged);
}

// 1. fogField() escapes the key; fogNoField() is the bare attribute.
$t->check(
    'fogField escapes a quote and an ampersand in the key',
    ' data-fog-field="a&quot;b&amp;c"' === FOGPage::fogField('a"b&c')
);
$t->check(
    'fogField puts nothing but the attribute around a plain key',
    ' data-fog-field="imageID"' === FOGPage::fogField('imageID')
);
$t->check(
    'fogNoField is the bare opt-out attribute',
    ' data-fog-no-field' === FOGPage::fogNoField()
);

// 1b. Fixtures: the scan, the typo check and the record comparison, on
// literal input.
$fixture = '<form id="a" action="x.php?node=host&amp;sub=edit&amp;id=1&amp;tab=t1">'
    . '<input name="declared" data-fog-field="k">'
    . '<input name="optout" data-fog-no-field>'
    . '<input name="bare">'
    . '<input type="radio" name="radio" value="1">'
    . '<input type="radio" name="radio" value="2">'
    . '<input type="submit" name="send">'
    . '<input name="fog_base">'
    . '</form>'
    . '<form id="b" action="x.php?node=other&amp;sub=edit"><input name="foreign"></form>'
    . '<form id="c" action="x.php?node=host&amp;sub=task"><input name="task"></form>'
    . '<form id="d" action=""><input name="noact"></form>'
    . '<input name="loose">';
$scan = ratchetScan($fixture, 'host');
$t->check(
    'scan fixture: bare input and a radio set count once, an empty action counts',
    ['a@x.php?node=host&sub=edit&id=1&tab=t1|bare',
     'a@x.php?node=host&sub=edit&id=1&tab=t1|radio',
     'd@|noact'] === $scan['untagged']
);
$t->check('scan fixture: declared input is declared', ['k'] === $scan['declared']);
$t->check('scan fixture: opt-out input is an opt-out', ['optout'] === $scan['optOut']);
$t->check(
    'scan fixture: a foreign node and a task sub are excluded and listed',
    ['x.php?node=other&sub=edit' => ['foreign'],
     'x.php?node=host&sub=task' => ['task']] === $scan['excluded']
);
$t->check(
    'scan fixture: an empty-action form is listed',
    ['noact'] === $scan['noAction']
);
$t->check(
    'scan fixture: a named control outside any form is listed, not counted',
    ['loose'] === $scan['outside']
);
// The repeated-name rule: one name, one declaration, in every copy of a form.
$mixedFixture = '<form id="m" action="x.php?node=host&amp;sub=edit&amp;id=1&amp;tab=t1">'
    . '<input name="two" data-fog-field="a"><input name="two" data-fog-field="b">'
    . '<input name="half" data-fog-field="a"><input name="half">'
    . '<input name="swap" data-fog-field="a"><input name="swap" data-fog-no-field>'
    . '<input name="same" data-fog-field="a"><input name="same" data-fog-field="a">'
    . '<input name="same2" data-fog-no-field><input name="same2" data-fog-no-field>'
    . '</form>'
    . '<form id="n" action="x.php?node=host&amp;sub=edit&amp;id=1&amp;tab=t2">'
    . '<input name="two" data-fog-field="c"></form>';
$mixedScan = ratchetScan($mixedFixture, 'host');
$t->check(
    'mixed fixture: two keys, a tag and none, a tag and an opt-out are found;'
    . ' identical copies and the same name in another form are not',
    [
        'm@x.php?node=host&sub=edit&id=1&tab=t1|two: yes:a vs yes:b',
        'm@x.php?node=host&sub=edit&id=1&tab=t1|half: yes:a vs none:',
        'm@x.php?node=host&sub=edit&id=1&tab=t1|swap: yes:a vs no:'
    ] === $mixedScan['mixed']
);
$t->check(
    'allowlist fixture: an opt-out off the list is a miss, one on it is not',
    ['b'] === ratchetOptOutMisses(['a', 'b', 'a'], ['a' => 'reason'])
    && [] === ratchetOptOutMisses(['a'], ['a' => 'reason'])
    && ['a'] === ratchetOptOutMisses(['a'], [])
);
$t->check(
    'typo fixture: a made-up key is a miss, a real key is not',
    ['bogus'] === ratchetTypoMisses(['k', 'bogus'], ['k' => 'col'])
);
$t->check(
    'verdict fixture: a row that matches has no failure',
    [] === ratchetVerdict(3, 'edit', ['a'], [3, 'edit', ['a']])
);
$t->check(
    'verdict fixture: a higher count fails',
    1 === count(ratchetVerdict(4, 'edit', [], [3, 'edit', []]))
);
$t->check(
    'verdict fixture: a lower count says to lower the record',
    ['lower the record to 2'] === ratchetVerdict(2, 'edit', [], [3, 'edit', []])
);
$t->check(
    'verdict fixture: a mechanism change fails',
    1 === count(ratchetVerdict(3, 'tabs', [], [3, 'edit', []]))
);
$t->check(
    'verdict fixture: a change in the unrendered tabs fails',
    1 === count(ratchetVerdict(3, 'tabs', ['a', 'b'], [3, 'tabs', ['a']]))
);
$t->check(
    'verdict fixture: a class at zero fails when a tab did not render',
    0 < count(ratchetVerdict(0, 'tabs', ['a'], [0, 'tabs', ['a']]))
);

// A class at zero may leave a tab unrendered only when the tab is pinned as
// drawing no input (slice 3b).
$t->check(
    'verdict fixture: a pinned unrendered tab at zero passes, an unpinned one fails',
    [] === ratchetVerdict(0, 'tabs', ['a'], [0, 'tabs', ['a']], ['a'])
    && 1 === count(ratchetVerdict(0, 'tabs', ['a', 'b'], [0, 'tabs', ['a', 'b']], ['a']))
);
$t->check(
    'draws-input fixture: a helper call, raw markup and each element are found; plain text is not',
    ratchetDrawsInput('echo self::makeInput("c", "x");')
    && ratchetDrawsInput("echo '<select name=\"x\">';")
    && ratchetDrawsInput("echo '<textarea>';")
    && !ratchetDrawsInput('echo $input; echo "<div>input</div>"; // makeInput in prose')
);

// 1c. The emitter scan, on literal source.
$t->check(
    'emitter fixture: a bare makeInput and a bare raw select are found',
    2 === count(ratchetEmitterScan(
        'function a() { return self::makeInput("c", "x", "", "text", "x", $v)'
        . ' . \'<select name="y">\'; }'
    ))
);
$t->check(
    'emitter fixture: fogField, fogNoField and a comment that names makeInput pass',
    [] === ratchetEmitterScan(
        'function a() { // makeInput( in a comment
            return self::makeInput("c", "x", "", "text", "x", $v, false, false, -1, -1, self::fogField("k"))
            . self::makeInput("c", "y", "", "text", "y", $v, false, false, -1, -1, self::fogNoField())
            . \'<select name="y"\' . self::fogNoField() . \'>\'; }'
    )
);
$t->check(
    'emitter fixture: a readonly inventory display passes',
    [] === ratchetEmitterScan(
        'function a() { return self::makeInput("c", \'inventory-x\', "", "text", "", $v, false, false, -1, -1, "", true); }'
    )
);
$t->check(
    'emitter fixture: a readonly Group inventory display (pu-N) passes, a bare pu does not',
    [] === ratchetEmitterScan(
        'function a() { return self::makeInput("c", \'pu-\' . $i, "", "text", "pu-" . $i, $v, false, false, -1, -1, "", true); }'
    )
    && 1 === count(ratchetEmitterScan(
        'function a() { return self::makeInput("c", \'pu\', "", "text", "pu", $v, false, false, -1, -1, "", true); }'
    ))
);
$t->check(
    'emitter fixture: a writable pu-x input (no readonly true) is NOT skipped',
    1 === count(ratchetEmitterScan(
        'function a() { return self::makeInput("c", \'pu-x\', "", "text", "pu-x", $v, false, false, -1, -1, ""); }'
    ))
    && 1 === count(ratchetEmitterScan(
        'function a() { return self::makeInput("c", \'pu-x\', "", "text", "pu-x", $v, false, false, -1, -1, "", false); }'
    ))
    // A trailing true in the `required` position (argument 7) is a
    // writable input, not the readonly shape.
    && 1 === count(ratchetEmitterScan(
        'function a() { return self::makeInput("c", \'pu-x\', "", "text", "pu-x", $v, true); }'
    ))
);
$t->check(
    'emitter fixture: adFieldsToDisplay without the tag flag is found, with it passes',
    1 === count(ratchetEmitterScan('function a() { $this->adFieldsToDisplay(1, 2, 3, 4, 5, false, true); }'))
    && [] === ratchetEmitterScan('function a() { $this->adFieldsToDisplay(1, 2, 3, 4, 5, false, true, false, true); }')
);

// 1d. The holes the scan has to shut, each with a literal that must go red.
// (a) A raw element needs its OWN declaration: a fogField( in the same
// statement, on another element, does not pass it.
$t->check(
    'scan fixture a: a raw input in an array beside a tagged makeInput is found',
    1 === count(ratchetEmitterScan(
        'function a() { return [ "x" => \'<input name="z">\','
        . ' "y" => self::makeInput("c", "y", "", "text", "y", $v, false, false, -1, -1, self::fogField("k")) ]; }'
    ))
);
$t->check(
    'scan fixture a: a raw input with its own tag, or one concatenated on, passes',
    [] === ratchetEmitterScan(
        'function a() { return [ "x" => \'<input name="z" data-fog-field="k">\','
        . ' "y" => \'<input name="w"\' . self::fogNoField() . \'>\' ]; }'
    )
);
$t->check(
    'scan fixture a: a tag on a later element does not pass an earlier one',
    1 === count(ratchetEmitterScan(
        'function a() { return \'<input name="a">\' . \'<input name="b"\' . self::fogField("b") . \'>\'; }'
    ))
);
$t->check(
    'scan fixture a: one tag cannot answer for two elements in one literal',
    1 === count(ratchetEmitterScan(
        'function a() { return \'<input name="a"><input name="b"\' . self::fogField("b") . \'>\'; }'
    ))
);
$t->check(
    'scan fixture a: a second tag on the last element does not pass an earlier bare one',
    1 === count(ratchetEmitterScan(
        'function a() { return \'<input name="a"><input name="b" data-fog-field="b" \' . self::fogField("c") . \'>\'; }'
    ))
);
$t->check(
    'scan fixture a: two calls after a literal cannot answer for two elements',
    1 === count(ratchetEmitterScan(
        'function a() { return \'<input name="a"><input name="b" \' . self::fogField("b") . self::fogField("a") . \'>\'; }'
    ))
);
$t->check(
    'scan fixture a: a declaration inside a later helper call does not pass a bare literal',
    1 === count(ratchetEmitterScan(
        'function a() { return \'<select name="x">\' . self::makeInput("c", "y", "", "text", "y", $v,'
        . ' false, false, -1, -1, self::fogField("y")); }'
    ))
    && 1 === count(ratchetEmitterScan(
        'function a() { return \'<select name="x"\' . strtoupper(self::fogField("y")) . \'>\'; }'
    ))
);
$t->check(
    'scan fixture a: an attribute name outside the element tag does not count',
    1 === count(ratchetEmitterScan(
        'function a() { return \'<input name="a"><script>$("[data-fog-field]")</script>\'; }'
    ))
);
// Known limits, by design of a token scan: markup assembled indirectly
// (sprintf, call_user_func, '<' . 'input', a tag on one branch of a ternary)
// is not seen, and the tag match is the bare word fogField. No host tab
// builds markup that way today, and the render pass catches any branch a
// state reaches.
// (b) A double-quoted string with a variable, and a heredoc, are scanned.
$t->check(
    'scan fixture b: a double-quoted raw input with a variable is found',
    1 === count(ratchetEmitterScan('function a($n) { return "<input name=\"$n\">"; }'))
);
$t->check(
    'scan fixture b: a heredoc raw select is found',
    1 === count(ratchetEmitterScan("function a(\$n) { return <<<HTML\n<select name=\"\$n\"></select>\nHTML;\n }"))
);
$t->check(
    'scan fixture b: a double-quoted raw input that carries its tag passes',
    [] === ratchetEmitterScan('function a($n) { return "<input name=\"$n\" data-fog-no-field>"; }')
);
// (c) The method set is transitive from the roots, follows self::, and holds
// the excluded names out.
/**
 * A stand-in page class that exists only to feed ratchetPageScan().
 */
class RatchetScanFixture
{
    public function edit()
    {
        return $this->tab() . $this->addForm();
    }
    private function tab()
    {
        return self::deep();
    }
    private static function deep()
    {
        return self::makeInput('c', 'x', '', 'text', 'x', '');
    }
    public function addForm()
    {
        return self::makeInput('c', 'z', '', 'text', 'z', '');
    }
    public static function makeInput($class, $name, $placeholder, $type, $id, $value)
    {
        return '';
    }
}
$fx = ratchetPageScan(
    ['edit'],
    ['/^addForm$/' => 'the create form'],
    [],
    'RatchetScanFixture'
);
$t->check(
    'scan fixture c: a method two calls below a root is scanned and its bare input found',
    ['edit', 'tab', 'deep', 'makeInput'] === $fx['methods'] && ['deep'] === array_keys($fx['bad'])
);
$t->check(
    'scan fixture c: an excluded method is named, not scanned',
    ['addForm' => 'the create form'] === $fx['skipped']
);

// 2. The derived class set, against the record.
$classes = ratchetDerive();
// The set is validated a second way: the classes whose edit() calls
// renderEditTabs(). A scan that silently finds nothing, or the wrong pages,
// cannot pass all of these.
$viaTabs = ratchetDerive('edit', 'renderEditTabs');
// ModuleManagement saves only the hosts of a module and draws no edit form
// (#4043), so it has no input to count. edit-field-module-db.test.php sends the
// fields of its old form and proves that they write nothing.
$t->check(
    'Module still saves through handleEditPost(), and still has no edit tabs',
    array_key_exists('Module', $classes) && !array_key_exists('Module', $viaTabs)
);
unset($classes['Module']);
$t->check(
    'the class set (editPost calls handleEditPost) equals the set whose'
    . ' edit() calls renderEditTabs',
    array_keys($classes) === array_keys($viaTabs)
);
$t->check('the class set has at least 17 classes', count($classes) >= 17);
$t->check('the class set contains Host', array_key_exists('Host', $classes));
foreach (array_diff_key(RECORD, $classes) as $class => $n) {
    $t->check(
        "$class: has a record but its editPost() no longer calls handleEditPost()",
        false
    );
}

// 2b. Every opt-out entry holds a reason and a `writes` value (#2748 slice 4a).
// The per-page database tests read the same entries and assert each `writes`.
$t->check(
    'writes fixture: the grammar takes none, columns, tables and both; it refuses the rest',
    ['columns' => [], 'tables' => []] === efoParseWrites('none')
    && ['columns' => ['a', 'b'], 'tables' => []] === efoParseWrites('columns: b, a')
    && ['columns' => ['a'], 'tables' => ['x']] === efoParseWrites('columns: a; tables: x')
    && null === efoParseWrites('')
    && null === efoParseWrites('a column')
    && null === efoParseWrites('columns: a; columns: b')
    && null === efoParseWrites('columns:')
);
foreach (RATCHET_OPTOUTS as $optClass => $entries) {
    foreach ($entries as $optName => $entry) {
        $t->check(
            "$optClass: opt-out '$optName' has a reason and a valid writes value",
            efoEntryOk($entry)
        );
    }
}

// 3. Every class: count, compare to the record, check the declared keys.
$viaEdit = [];
$extraStates = ratchetExtraStates();
foreach ($classes as $class => $model) {
    // IpxeManagement names its hook class 'Ipxe' (an unrelated model, the
    // PXE client table) in handleEditPost(); the page edits PXEMenuOptions.
    $model = RATCHET_MODEL[$class] ?? $model;
    $why = '';
    $baseline = true;
    $results = [];
    // The page's own edit() first, for both base states. If either cannot
    // finish, both are rendered tab by tab, so one mechanism covers the
    // class.
    $mode = 'edit';
    foreach (['edit', 'tabs'] as $try) {
        $mode = $try;
        $results = [];
        // Only the failures of the mode that is kept are reported.
        $why = '';
        foreach ([false, true] as $full) {
            try {
                $results[$full ? 'full' : 'blank'] = ratchetRenderChild(
                    $class,
                    $model,
                    $full,
                    $try
                );
            } catch (\Throwable $e) {
                $why .= "[$try " . ($full ? 'full' : 'blank') . '] '
                    . $e->getMessage() . ' ';
            }
        }
        if (2 === count($results) || ('tabs' === $try && $results)) {
            break;
        }
        if ('tabs' === $try) {
            $results = [];
        }
    }
    // The extra states, in the class's mode. One that cannot render is
    // named, with the branches it did not exercise.
    $notExercised = [];
    foreach ($extraStates[$class] ?? [] as $name => $spec) {
        try {
            $results[$name] = ratchetRenderChild($class, $model, true, $mode, $spec[0]);
        } catch (\Throwable $e) {
            $notExercised[] = "state '$name' did not render ("
                . substr($e->getMessage(), 0, 60) . '): not exercised: ' . $spec[1];
        }
    }
    $declared = [];
    $optOut = [];
    $noAction = [];
    $excluded = [];
    $outside = [];
    $untagged = [];
    $missed = [];
    $mixed = [];
    $sawOuSelect = false;
    $sawPasswordSet = false;
    foreach ($results as $res) {
        if ('edit' === $mode) {
            $baseline = $baseline && false !== strpos($res['html'], 'id="fog-edit-base"');
        }
        $sawOuSelect = $sawOuSelect || 1 === preg_match('/<select[^>]*name="ou"/', $res['html']);
        $sawPasswordSet = $sawPasswordSet
            || 1 === preg_match('/id="menu-password-status"[^>]*>A password is set\./', $res['html']);
        $scan = ratchetScan($res['html'], strtolower($class));
        $untagged = array_merge($untagged, $scan['untagged']);
        $declared = array_merge($declared, $scan['declared']);
        $optOut = array_merge($optOut, $scan['optOut']);
        $noAction = array_merge($noAction, $scan['noAction']);
        $outside = array_merge($outside, $scan['outside']);
        $mixed = array_merge($mixed, $scan['mixed']);
        foreach ($scan['excluded'] as $action => $names) {
            $excluded[$action] = array_values(array_unique(
                array_merge($excluded[$action] ?? [], $names)
            ));
        }
        // Per state: a tab listed but not finished in ANY state is named,
        // even when another state rendered it.
        $missed = array_merge($missed, array_diff($res['listed'], $res['done']));
    }
    // The union of the distinct pairs over every state that rendered.
    $count = count(array_unique($untagged));
    if (!$results) {
        $mechanism = 'scan';
        $count = ratchetSourceCount($class);
        $unrendered = [];
    } else {
        $mechanism = $mode;
        $unrendered = 'tabs' === $mode ? array_values(array_unique($missed)) : [];
    }
    sort($unrendered);
    $record = RECORD[$class] ?? null;
    echo str_pad($class, 13) . ' count=' . str_pad((string)$count, 3)
        . ' record=' . str_pad((null === $record ? '-' : (string)$record[0]), 3)
        . ' via ' . $mechanism
        . ('edit' === $mechanism ? ($baseline ? ', fog-edit-base emitted' : ', NO fog-edit-base') : '')
        . ' (' . count($results) . ' states)'
        . ('' !== $why && 'scan' === $mechanism ? ' cannot render: ' . trim($why) : '')
        . "\n";
    // A base state that failed while another rendered (tabs mode keeps one
    // result) is printed too, as the header promises.
    if ('' !== $why && 'scan' !== $mechanism) {
        echo '              STATE NOT RENDERED: ' . trim($why) . "\n";
    }
    if ('edit' === $mechanism && $baseline) {
        $viaEdit[] = $class;
    }
    if ($unrendered) {
        echo '              TABS NOT RENDERED, not counted: ' . implode(', ', $unrendered) . "\n";
    }
    foreach ($notExercised as $line) {
        echo "              $line\n";
    }
    if (null === $record) {
        $newRow = "'$class' => [$count, '$mechanism', ["
            . ($unrendered ? "'" . implode("', '", $unrendered) . "'" : '') . ']],';
        echo "              new class: record $newRow\n";
        $record = [$count, $mechanism, $unrendered];
    }
    foreach (RATCHET_UNREACHED[$class] ?? [] as $line) {
        echo "              not reached by a render, guarded by the source scan: $line\n";
    }
    if ($untagged) {
        echo '              untagged (form|name): '
            . implode(', ', array_unique($untagged)) . "\n";
    }
    if ($optOut) {
        echo '              opt-outs: ' . implode(', ', array_unique($optOut)) . "\n";
    }
    foreach ($excluded as $action => $names) {
        echo '              form posts elsewhere, not counted: ' . $action . ' ('
            . implode(', ', array_unique($names)) . ")\n";
    }
    if ($noAction) {
        echo '              forms with no action, counted: '
            . implode(', ', array_unique($noAction)) . "\n";
    }
    if ($outside) {
        echo '              named inputs outside any form, not counted: '
            . implode(', ', array_unique($outside)) . "\n";
    }
    $pinnedTabs = array_keys(RATCHET_UNRENDERED[$class] ?? []);
    $fails = ratchetVerdict($count, $mechanism, $unrendered, $record, $pinnedTabs);
    // A tab a class at zero leaves unrendered must draw no input.
    foreach (RATCHET_UNRENDERED[$class] ?? [] as $tabId => $spec) {
        $t->check(
            "$class: unrendered tab $tabId $spec[2]",
            !ratchetDrawsInput(ratchetSourceOfTab($spec[0], $spec[1]))
        );
    }
    if (!$fails) {
        $t->check("$class: the row matches the record", true);
    }
    foreach ($fails as $f) {
        $t->check("$class: $f", false);
    }
    // One name must say one thing in every copy (#2748 slice 3a).
    $mixed = array_values(array_unique($mixed));
    foreach ($mixed as $m) {
        $t->check("$class: one name carries different declarations: $m", false);
    }
    if (!$mixed) {
        $t->check("$class: every repeated name carries the same declaration", true);
    }
    // Every opt-out is on the page's pinned list. A class with an opt-out and
    // no entry fails: the check fails closed.
    $off = ratchetOptOutMisses($optOut, RATCHET_OPTOUTS[$class] ?? []);
    foreach ($off as $name) {
        $t->check(
            "$class: opt-out input '$name' is not on the page's allowlist"
            . ' (RATCHET_OPTOUTS)',
            false
        );
    }
    if (!$off) {
        $t->check("$class: every opt-out input is on the page's allowlist", true);
    }
    if ('Host' === $class) {
        // A zero record is only worth what the render reached.
        $t->check('Host: a state drew the AD OU as a select', $sawOuSelect);
        foreach (['name', 'description', 'archID', 'imageID', 'kernel',
            'kernelArgs', 'init', 'kernelDevice', 'ADDomain', 'ADOU', 'ADUser'] as $tag) {
            $t->check("Host: a render drew an input declared $tag", in_array($tag, $declared, true));
        }
    }
    // A secret is never declared: a 409 on it must show no value. Every
    // declared key of every page is checked against the redaction registry
    // (Redaction::isSensitive: the declared secrets and the credential-shaped
    // names), not against a list of names that this file keeps.
    // COPIED_VALUE_SECRETS (Printer uri, Snapin args, iPXE params) are the
    // exception: they are ordinary edit fields that may embed a credential,
    // posted verbatim. They stay declared, so a stale edit of one still gets
    // a 409, and _editConflictEntry() withholds their values in that 409.
    // WRITE_ONLY_SECRETS (#2765, #2776) are declared too: the page renders
    // each empty and an empty post keeps the stored value, so a 409 names the
    // field and _editConflictEntry() strips the value (a secret entry).
    $copied = array_merge(
        \FOG\Auth\Redaction::COPIED_VALUE_SECRETS[strtolower($model)] ?? [],
        WRITE_ONLY_SECRETS[strtolower($model)] ?? []
    );
    foreach (array_unique($declared) as $key) {
        if (in_array(strtolower($key), $copied, true)) {
            continue;
        }
        $t->check(
            "$class: declared key $key is not a redaction secret (a secret opts out)",
            !\FOG\Auth\Redaction::isSensitive($model, $key)
        );
    }
    if ('StorageNode' === $class) {
        $t->check(
            'StorageNode: a render drew pass and apikey as declared write-only secrets, and neither opts out',
            in_array('pass', $declared, true) && in_array('key', $declared, true)
            && !in_array('pass', $optOut, true) && !in_array('apikey', $optOut, true)
        );
    }
    if ('Ipxe' === $class) {
        $t->check(
            'Ipxe: a render drew the menu password opt-out',
            in_array('menupassword', $optOut, true)
        );
        // The state with a stored password must have reached the page: its
        // status line then reads "A password is set." (the data attributes
        // hold both texts, so the match is on the span's own text).
        $t->check(
            'Ipxe: a state drew the menu password as set',
            $sawPasswordSet
        );
    }
    // Site catchall is an opt-out, not a column (#2748 slice 4a): a render
    // must have drawn it, and it must not be declared.
    if ('Site' === $class) {
        $t->check(
            'Site: a render drew the catchall opt-out, and none declares it',
            in_array('catchall', $optOut, true) && !in_array('catchall', $declared, true)
        );
    }
    // Slice 4b opt-outs: a render must have drawn each, and none is declared.
    foreach ([
        'Group' => ['andHosts', 'action', 'pmaddod', 'pmadd'],
        'RegProfile' => ['nextnumber', 'nextnumbershown'],
        // Slice 4c. tasktype[] is drawn only by the 'tasktypes' state.
        'Role' => ['allperm', 'permission[]', 'nobox[]', 'tasktypeall', 'tasktype[]'],
        'User' => ['password', 'password_name', 'enabled']
    ][$class] ?? [] as $name) {
        $t->check(
            "$class: a render drew the $name opt-out, and none declares it",
            in_array($name, $optOut, true) && !in_array($name, $declared, true)
        );
    }
    // User authsource is two inputs: the read-only display opts out, and
    // returnlocal is declared authsource. Both must have been drawn.
    if ('User' === $class) {
        $t->check(
            'User: a render drew the authsource display opt-out and the declared returnlocal',
            in_array('authsource', $optOut, true) && in_array('authsource', $declared, true)
        );
    }
    if ('StorageNode' === $class) {
        $t->check(
            'StorageNode: a state drew the Addresses remove checkbox',
            in_array('removeaddresses[]', $optOut, true)
        );
    }
    // A zero record is only worth what the render reached: each converted
    // page must have drawn an input for each of these keys.
    foreach ([
        'Printer' => ['name', 'description', 'config', 'port', 'file', 'ip',
            'model', 'configFile', 'uri'],
        'Image' => ['name', 'description', 'path', 'compress', 'osID',
            'imageTypeID', 'imagePartitionTypeID', 'archID', 'format',
            'protected', 'isEnabled', 'toReplicate', 'wimCompress',
            'cleanBootEntries', 'wimRecovery', 'wimFastStartupOff'],
        'Snapin' => ['name', 'description', 'packtype', 'runWith', 'runWithArgs',
            'file', 'args', 'protected', 'isEnabled', 'toReplicate', 'hide',
            'beforeSoftware', 'os', 'timeout', 'returnCodes', 'rerunLimit'],
        'StorageNode' => ['name', 'description', 'storagegroupID', 'ip', 'webroot',
            'maxClients', 'sshport', 'ftpport', 'isMaster', 'isEnabled', 'isGraphEnabled',
            'serveHttps', 'pullHttps', 'graphcolor', 'interface', 'bandwidth',
            'imagingBudget', 'bitrate', 'helloInterval', 'path', 'ftppath',
            'snapinpath', 'sslpath', 'user'],
        'Ipxe' => ['name', 'description', 'params', 'args', 'regMenu', 'default',
            'hotkey', 'keysequence', 'order', 'submenu', 'parent'],
        'Bundle' => ['name', 'description'],
        'Site' => ['name', 'description'],
        'StorageGroup' => ['name', 'description', 'trustedcidrs'],
        'SyncPath' => ['name', 'path', 'isEnabled', 'toReplicate'],
        'UserGroup' => ['name', 'description'],
        // Slice 4b.
        'Group' => ['name', 'description', 'order', 'expectedHosts', 'autoSpeedSplit'],
        'RegProfile' => ['name', 'slug', 'description', 'mask', 'imageID', 'productKey',
            'deploy', 'enabled', 'manageMenu'],
        'Software' => ['name', 'description', 'backend', 'package', 'version', 'state',
            'source', 'args', 'timeout', 'returnCodes', 'isEnabled', 'stopSnapins', 'cache'],
        // Slice 4c. returnlocal is declared authsource, and the render needs
        // an account with an auth source to draw it.
        'Role' => ['name', 'description', 'allowednetworks'],
        'User' => ['name', 'display', 'apionly', 'api', 'authsource']
    ][$class] ?? [] as $tag) {
        $t->check("$class: a render drew an input declared $tag", in_array($tag, $declared, true));
    }
    $misses = ratchetTypoMisses($declared, ratchetKeys($model));
    foreach (array_unique($declared) as $key) {
        $t->check(
            "$class: data-fog-field=\"$key\" is a key of the model's"
            . ' $databaseFields',
            !in_array($key, $misses, true)
        );
    }
}

// 3b. The source scan of each converted page's edit-tab methods. These pages
// are recorded at zero and a render is a lower bound, so this holds the
// branches a render cannot reach: every input-emitting call in those methods
// declares its column or opts out.
foreach (ratchetScanPlans() as $class => $plan) {
    $pageScan = ratchetPageScan(...$plan[0]);
    echo "$class source scan: " . implode(', ', $pageScan['methods']) . "\n";
    foreach ($pageScan['skipped'] as $name => $reason) {
        echo "              not scanned: $name ($reason)\n";
    }
    foreach ($plan[1] as $name) {
        $t->check(
            "$class source scan covers $name",
            in_array($name, $pageScan['methods'], true)
        );
    }
    foreach ($pageScan['bad'] as $name => $calls) {
        foreach ($calls as $call) {
            $t->check("$class $name: an input without fogField( or fogNoField( ($call)", false);
        }
    }
    if (!$pageScan['bad']) {
        $t->check(
            "$class source scan: every input-emitting call declares its column or opts out",
            true
        );
    }
}

// 3c. Two Ipxe inputs are built in the browser, so no render holds them: the
// Remove password flag (clearpassword) and the keep-the-script-check box
// (keeplegacypassword). Each is a command or a confirmation, not a column, so
// each must carry the opt-out in its own tag. A source pin, because the
// server markup never has them.
foreach ([
    'clearpassword' => 'fog.ipxe.edit.js',
    'keeplegacypassword' => 'fog.ipxe.script.js'
] as $inputName => $jsFile) {
    $js = (string)file_get_contents(
        dirname(__DIR__) . '/packages/web/management/js/fog/ipxe/' . $jsFile
    );
    $t->check(
        "Ipxe: the browser-built $inputName input carries data-fog-no-field",
        1 === preg_match('/<input\b[^>]*\bname="' . $inputName . '"[^>]*\bdata-fog-no-field\b/', $js)
    );
}

// 4. Rendering is the guard. Host and at least two more classes must render
// through their own edit() with a found object, so the page emits the edit
// baseline. A class that falls back to a scan or to tab-by-tab rendering is
// named above, and may move to render once, in the pull request that makes
// it render.
$t->check(
    'Host renders through edit() with fog-edit-base emitted',
    in_array('Host', $viaEdit, true)
);
$t->check(
    'at least three classes render through edit() with fog-edit-base emitted',
    count($viaEdit) >= 3
);

$t->finish();
