<?php
/**
 * The create-task form's multicast IP family, and its refusal on a schedule.
 *
 * #2152. The shared tasking form offers Auto / IPv4 / IPv6 on a multicast
 * task only. FOGPage::multicastFamilyFor() reads the posted value: any task
 * that is not multicast gets 0 (Auto); an unknown value is refused; and a
 * scheduled task refuses a non-Auto family, because scheduledTasks has no
 * column for it and dropping the choice silently would send the session in
 * the wrong family.
 *
 * Usage: php tests/multicast-family-schedule.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require __DIR__ . '/lib/fog-test-harness.php';

use FOG\Items\TaskType;

FogTestHarness::boot('multicast-family-schedule');
FogTestHarness::fakeDb();

$t = new FogChecks();

/**
 * Calls multicastFamilyFor() and returns its result or the refusal.
 *
 * @param mixed  $posted       the posted value
 * @param bool   $isMulticast  whether the task is multicast
 * @param string $scheduleType instant, single or cron
 *
 * @return array [family or null, exception message or null]
 */
function familyFor($posted, $isMulticast, $scheduleType)
{
    try {
        return [
            FogTestHarness::callStatic(
                'FOGPage',
                'multicastFamilyFor',
                [$posted, $isMulticast, $scheduleType]
            ),
            null,
        ];
    } catch (\Exception $e) {
        return [null, $e->getMessage()];
    }
}

foreach ([['0', 0], ['4', 4], ['6', 6], [null, 0], ['', 0]] as list($posted, $want)) {
    $t->check(
        'instant multicast, posted ' . var_export($posted, true) . ": family $want",
        [$want, null] === familyFor($posted, true, 'instant')
    );
}
foreach (['single', 'cron'] as $schedule) {
    foreach (['4', '6'] as $posted) {
        list($family, $error) = familyFor($posted, true, $schedule);
        $t->check(
            "$schedule multicast, IPv$posted: refused",
            null === $family
            && null !== $error
            && false !== strpos($error, 'Auto multicast IP family')
        );
    }
    $t->check(
        "$schedule multicast, Auto: accepted",
        [0, null] === familyFor('0', true, $schedule)
    );
}
list($family, $error) = familyFor('5', true, 'instant');
$t->check(
    'an unknown family is refused',
    null === $family && false !== strpos((string)$error, 'Unknown multicast IP family')
);
$t->check(
    'a task that is not multicast is Auto, whatever was posted',
    [0, null] === familyFor('6', false, 'single')
);

// The form shows the select on a multicast task only.
$page = (new \ReflectionClass('FOG\Pages\HostManagement'))
    ->newInstanceWithoutConstructor();
$fields = new \ReflectionMethod($page, 'taskingOptionFields');
$fields->setAccessible(true);
$multicast = implode('', array_keys($fields->invoke($page, TaskType::MULTICAST, 'x')))
    . implode('', $fields->invoke($page, TaskType::MULTICAST, 'x'));
$deploy = implode('', array_keys($fields->invoke($page, TaskType::DEPLOY, 'x')))
    . implode('', $fields->invoke($page, TaskType::DEPLOY, 'x'));
$t->check(
    'a multicast task form has the family select',
    false !== strpos($multicast, 'name="mcastFamily"')
    && false !== strpos($multicast, '<option value="0" selected>')
    && false !== strpos($multicast, '<option value="4">')
    && false !== strpos($multicast, '<option value="6">')
);
$t->check(
    'a deploy task form has no family select',
    false === strpos($deploy, 'mcastFamily')
);

$t->finish();
