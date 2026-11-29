<?php
/**
 * Who may open and save the boot menu order, and what a write may put in the
 * Display Order column (#2200).
 *
 * Two gates, both executed rather than read as source:
 *
 *  - The order page (?node=ipxe&sub=order) takes ipxe.edit for the view as
 *    well as the save. Left to the default, a GET resolves to ipxe.view,
 *    because the sub has no verb prefix. resolvePagePermission() is the call
 *    the router makes, so an override edited out fails here.
 *  - PXEMenuOptions::save() refuses a Display Order that is not blank and not
 *    a whole number from 0 up. The REST create and update routes set fields
 *    without the add and edit forms, so the rule has to sit in the model.
 *
 * Boots through FogTestHarness with a fake DB, as
 * certificate-management-permission.test.php does. Nothing here touches a
 * real database.
 *
 * Usage: php tests/pxe-menu-order-gate.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require_once __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('pxe-menu-order-gate');
FogTestHarness::fakeDb();

$t = new FogChecks();

$t->check(
    'GET ?node=ipxe&sub=order resolves to ipxe.edit',
    'ipxe.edit' === FOG\Auth\Authorization::resolvePagePermission('ipxe', 'order', false)
);
$t->check(
    'POST ?node=ipxe&sub=order resolves to ipxe.edit',
    'ipxe.edit' === FOG\Auth\Authorization::resolvePagePermission('ipxe', 'order', true)
);
$t->check(
    'the ipxe list still resolves to ipxe.view',
    'ipxe.view' === FOG\Auth\Authorization::resolvePagePermission('ipxe', 'list', false)
);

/**
 * Whether save() refuses this Display Order.
 *
 * @param mixed $value what the caller sets
 *
 * @return bool
 */
$refused = function ($value) {
    $item = new FOG\Items\PXEMenuOptions();
    $item->set('name', 'fog.test')->set('order', $value);
    try {
        $item->save();
    } catch (\InvalidArgumentException $e) {
        return true;
    }
    return false;
};
/**
 * The order the item holds after save() accepted this value.
 *
 * @param mixed $value what the caller sets
 *
 * @return mixed
 */
$kept = function ($value) {
    $item = new FOG\Items\PXEMenuOptions();
    $item->set('name', 'fog.test')->set('order', $value);
    $item->save();
    return $item->get('order');
};

foreach (['-1', '1.5', '1e3', 'abc', '+3', '2147483648', -5, 2.5, ['1']] as $v) {
    $t->check('save() refuses order ' . json_encode($v), $refused($v));
}
// get() reads a NULL field back as '' (FOGController::get()), and save() binds
// a nullable INT column's '' or null as a real NULL (emptyValueFor()).
$t->check('save() keeps blank as no order',
    '' === $kept('') && '' === $kept(null) && '' === $kept('  '));
$t->check('save() keeps 0 as the integer 0', 0 === $kept('0'));
$t->check('save() keeps a number string as an integer', 7 === $kept('7'));

$t->finish();
