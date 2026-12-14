<?php
/**
 * Values that may embed a credential are redacted where they are copied.
 *
 * Printer.uri can be ipp://user:pass@host, and Snapin.args, Snapin.runWithArgs
 * and PXEMenuOptions.params are command lines. None matches
 * Redaction::CREDENTIAL_PATTERN. Redaction::COPIED_VALUE_SECRETS redacts them
 * in the two records another reader sees: the edit-conflict entry
 * (FOGController::_editConflictEntry) and the audit change row
 * (Redaction::values(), called by Audit::record).
 *
 * The list is deliberately NOT a Route emit tier, so the API payloads, the
 * request filters and the export columns must stay as they were. This test
 * pins both halves.
 *
 * Requires no database.
 *
 * PHP version 7.4+
 *
 * @category Tests
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

require __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('copied-value-secrets-redaction');
$db = FogTestHarness::fakeDb();

use FOG\Auth\Redaction;
use FOG\Items\Printer;
use FOG\Items\PXEMenuOptions;
use FOG\Items\Snapin;
use FOG\Router\Route;

$t = new FogChecks();

$cases = [
    ['printer', Printer::class, 'uri', 'ipp://user:pass@host/p'],
    ['snapin', Snapin::class, 'args', '/p hunter2'],
    ['snapin', Snapin::class, 'runWithArgs', '-pw hunter2'],
    ['pxemenuoptions', PXEMenuOptions::class, 'params', 'set pw hunter2'],
];

// 1. The 409 conflict entry and the audit change row carry no value.
$entry = new \ReflectionMethod(\FOG\Base\FOGController::class, '_editConflictEntry');
$entry->setAccessible(true);
foreach ($cases as list($key, $cls, $field, $secret)) {
    $obj = new $cls();
    $baseline = new \ReflectionProperty(\FOG\Base\FOGController::class, 'editBaseline');
    $baseline->setAccessible(true);
    $baseline->setValue($obj, [$field => 'base']);
    $original = new \ReflectionProperty(\FOG\Base\FOGController::class, 'original');
    $original->setAccessible(true);
    $original->setValue($obj, [$field => 'old ' . $secret]);
    $got = $entry->invoke($obj, $field, 'new ' . $secret);
    $t->check(
        "$key.$field: the 409 entry is marked secret",
        true === ($got['secret'] ?? false)
    );
    $t->check(
        "$key.$field: the 409 entry carries no value",
        false === strpos(json_encode($got), 'hunter2')
        && false === strpos(json_encode($got), 'pass@')
        && !isset($got['yours']) && !isset($got['theirs'])
    );
    $row = Redaction::values($obj, $field, 'old ' . $secret, 'new ' . $secret);
    $t->check(
        "$key.$field: the audit change row is redacted",
        ['old' => null, 'new' => null, 'redacted' => 1] === $row
    );
}

// The real caller: Audit::changes() stores a redacted row, with no value.
$bound = [];
$db->responder = function ($sql, $params) use (&$bound) {
    if (0 === strpos($sql, 'INSERT INTO `auditChange`')) {
        $bound[] = $params;
    }
    return null;
};
$header = (new \FOG\Items\AuditLog())->set('id', 5);
\FOG\Audit\Audit::changes(
    $header,
    new Snapin(),
    7,
    ['runWithArgs' => ['-pw old-hunter2', '-pw new-hunter2']]
);
$stored = json_encode($bound);
$t->check(
    'Audit::changes() writes a row for the Snapin runWithArgs change',
    '[]' !== $stored
);
$t->check(
    'the Snapin runWithArgs audit row is redacted and carries no value',
    false === strpos($stored, 'hunter2')
    && false !== strpos($stored, ':acRedacted_insert":1')
);

// An ordinary field of the same models is still recorded.
$t->check(
    'printer.name is still recorded',
    0 === Redaction::values(new Printer(), 'name', 'a', 'b')['redacted']
);

// 2. The API, the filters and the export columns are unchanged.
$map = Route::sensitiveFieldMap();
$emitted = [
    'printer' => ['uri' => 'ipp://u:p@h', 'name' => 'x'],
    'snapin' => ['args' => 'a', 'runWithArgs' => 'b', 'name' => 'x'],
    'pxemenuoptions' => ['params' => 'p', 'name' => 'x'],
];
foreach ($emitted as $class => $row) {
    $t->check(
        "$class: a single GET payload (always tier only) is byte-identical",
        $row === Route::stripSensitive($class, $row, true)
    );
    $t->check(
        "$class: a list payload (both tiers) is byte-identical",
        $row === Route::stripSensitive($class, $row, false)
    );
    $t->check(
        "$class: no filter is refused and no export column is dropped",
        [] === array_values(
            array_intersect(array_keys($row), Route::unfilterableFields($class))
        )
    );
    $t->check(
        "$class: Route's registries hold none of the four",
        [] === (array)($map['always'][$class] ?? [])
        && [] === (array)($map['fields'][$class] ?? [])
    );
}

$t->finish();
