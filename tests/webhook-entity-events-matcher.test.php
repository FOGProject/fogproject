<?php
/**
 * Who receives a host, image or snapin webhook event (#3216, ADR 0051).
 *
 * THE RISK. A host, image or snapin event reaches an endpoint owner who may
 * not see that object: no webhook.view, no <class>.view, or an object in a
 * site the owner is not in. A deleted object has no site left, so a
 * site-limited owner gets `*.deleted` only when the audience stored with the
 * event names the owner, and nothing when it does not or is missing (fail
 * closed). A task event and webhook.test must behave as before.
 *
 * No database. Matcher::$policy replaces the checks that read the database
 * with a table of callables.
 *
 * Usage: php tests/webhook-entity-events-matcher.test.php
 * Exit status 0 = pass, 1 = fail.
 *
 * PHP version 7.4+
 *
 * @category Tests
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

use FOG\Webhook\EntityEvents;
use FOG\Webhook\Matcher;

require __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('webhook-entity-events-matcher');

$t = new FogChecks();

// Owners: 1 holds '*'. 2 holds webhook.view and host.view and sees host 7 and
// image 5 only. 3 holds no webhook.view. 4 is unscoped (catch-all site) with
// view. 5 holds webhook.view but no host.view or image.view. 6 holds
// webhook.view and snapin.view and no site grant at all. 9 is gone.
$views = [
    1 => ['webhook.view', 'host.view', 'image.view', 'snapin.view'],
    2 => ['webhook.view', 'host.view', 'image.view', 'snapin.view'],
    3 => ['host.view', 'image.view', 'snapin.view'],
    4 => ['webhook.view', 'host.view', 'image.view', 'snapin.view'],
    5 => ['webhook.view'],
    6 => ['webhook.view', 'snapin.view'],
    9 => ['webhook.view', 'host.view', 'image.view', 'snapin.view']
];
$base = [
    'exists' => static function ($o) {
        return 9 !== $o;
    },
    'can' => static function ($perm, $o) use ($views) {
        return in_array($perm, $views[$o] ?? [], true);
    },
    'inScope' => static function ($h, $o) {
        return 1 === $o || 4 === $o || (2 === $o && 7 === $h);
    },
    'unrestricted' => static function ($o) {
        return 1 === $o;
    },
    'unscoped' => static function ($o) {
        return 4 === $o;
    }
];
/**
 * The questions the policy was asked about an object.
 *
 * @param array|null $add   One question to record, or null to only read.
 * @param bool       $reset True to forget the recorded ones first.
 *
 * @return array
 */
function askedAboutObjects($add = null, $reset = false)
{
    static $calls = [];
    if ($reset) {
        $calls = [];
    }
    if (null !== $add) {
        $calls[] = $add;
    }
    return $calls;
}
$withScope = $base + [
    'objectInScope' => static function ($class, $id, $o) {
        askedAboutObjects([$class, $id, $o]);
        // Site-limited owner 2 sees host 7 and image 5. Nothing else, and a
        // deleted object (no row) is in no scope.
        return 2 === $o && (('host' === $class && 7 === $id) || ('image' === $class && 5 === $id));
    }
];
$payload = static function ($class, $id) {
    return ['id' => 'x', 'type' => $class, 'occurredAt' => 'now', 'data' => [$class . 'ID' => $id]];
};
Matcher::$policy = $withScope;

$names = (new \ReflectionClassConstant(EntityEvents::class, 'WIRE_NAMES'))->getValue();
$t->check('the nine names are the ones EntityEvents sends', 9 === count($names) && 9 === count(array_unique($names)));
foreach (['host', 'image', 'snapin'] as $class) {
    foreach (['created', 'updated', 'deleted'] as $what) {
        $t->check("$class.$what is a name", in_array("$class.$what", $names, true));
    }
}

// An unrestricted owner and an unscoped owner get every object, with no scope question.
askedAboutObjects(null, true);
$t->check('unrestricted owner: a host event', Matcher::ownerMayReceiveEvent(1, 'host.created', $payload('host', 99)));
$t->check('unscoped owner: an image event', Matcher::ownerMayReceiveEvent(4, 'image.updated', $payload('image', 99)));
$t->check('unrestricted and unscoped owners are not asked about the object', [] === askedAboutObjects());

// A site-limited owner gets the objects in scope only.
$t->check('limited owner: a host in scope', Matcher::ownerMayReceiveEvent(2, 'host.updated', $payload('host', 7)));
$t->check('limited owner: a host out of scope gets nothing', !Matcher::ownerMayReceiveEvent(2, 'host.updated', $payload('host', 8)));
$t->check('limited owner: an image in scope', Matcher::ownerMayReceiveEvent(2, 'image.created', $payload('image', 5)));
$t->check('limited owner: the same id of another class is another object', !Matcher::ownerMayReceiveEvent(2, 'snapin.created', $payload('snapin', 5)));
askedAboutObjects(null, true);
Matcher::ownerMayReceiveEvent(2, 'snapin.updated', $payload('snapin', 5));
$t->check('the scope question names the class, the id and the owner', [['snapin', 5, 2]] === askedAboutObjects());

// Deleted: no row, so no scope. With no stored audience a limited owner gets
// nothing (fail closed); the others still do.
$t->check('limited owner: a deleted host gets nothing (fail closed)', !Matcher::ownerMayReceiveEvent(2, 'host.deleted', $payload('host', 123)));
$t->check('limited owner: a deleted image gets nothing even if the id was in scope once', !Matcher::ownerMayReceiveEvent(2, 'image.deleted', $payload('image', 999)));

// The stored audience (webhookEvents.wevAudience): the owners who could see
// the object at the moment of the delete.
askedAboutObjects(null, true);
$t->check('audience: a limited owner in the audience gets the deleted host', Matcher::ownerMayReceiveEvent(2, 'host.deleted', $payload('host', 123), '[2]'));
$t->check('audience: the same, with the list already decoded', Matcher::ownerMayReceiveEvent(2, 'host.deleted', $payload('host', 123), [2]));
$t->check('audience: a limited owner who is not in it gets nothing', !Matcher::ownerMayReceiveEvent(2, 'host.deleted', $payload('host', 123), '[3,8]'));
$t->check('audience: an empty list gets nothing', !Matcher::ownerMayReceiveEvent(2, 'host.deleted', $payload('host', 123), '[]'));
$t->check('audience: a missing column (null) gets nothing', !Matcher::ownerMayReceiveEvent(2, 'host.deleted', $payload('host', 123), null));
$t->check('audience: text that is not a list gets nothing', !Matcher::ownerMayReceiveEvent(2, 'host.deleted', $payload('host', 123), 'garbage'));
$t->check('audience: an unscoped owner needs no entry', Matcher::ownerMayReceiveEvent(4, 'host.deleted', $payload('host', 123), '[]'));
$t->check('audience: an unrestricted owner needs no entry', Matcher::ownerMayReceiveEvent(1, 'image.deleted', $payload('image', 123), null));
$t->check('audience: it is not a way past webhook.view', !Matcher::ownerMayReceiveEvent(3, 'host.deleted', $payload('host', 123), '[3]'));
$t->check('audience: it is not a way past the class view permission', !Matcher::ownerMayReceiveEvent(5, 'host.deleted', $payload('host', 123), '[5]'));
$t->check('audience: it is not a way past an owner that is gone', !Matcher::ownerMayReceiveEvent(9, 'host.deleted', $payload('host', 123), '[9]'));
$t->check('audience: the decision for a delete does not ask the object scope', [] === askedAboutObjects());
$t->check('audience: it does not apply to an update', !Matcher::ownerMayReceiveEvent(2, 'host.updated', $payload('host', 123), '[2]'));
$t->check('isSiteLimited: owner 2 is, owners 1, 4 and 9 are not', Matcher::isSiteLimited(2) && !Matcher::isSiteLimited(1) && !Matcher::isSiteLimited(4) && !Matcher::isSiteLimited(9));
$t->check('subjectOf names the class and the id, and is null for a task event', ['image', 5] === EntityEvents::subjectOf('image.deleted', $payload('image', 5)) && null === EntityEvents::subjectOf('task.failed', $payload('image', 5)) && null === EntityEvents::subjectOf('host.updated', ['data' => []]));
$t->check('unrestricted owner: a deleted snapin', Matcher::ownerMayReceiveEvent(1, 'snapin.deleted', $payload('snapin', 12)));
$t->check('unscoped owner: a deleted host', Matcher::ownerMayReceiveEvent(4, 'host.deleted', $payload('host', 12)));

// Permissions.
$t->check('no webhook.view: nothing, in scope or not', !Matcher::ownerMayReceiveEvent(3, 'host.created', $payload('host', 7)));
$t->check('no host.view: no host event', !Matcher::ownerMayReceiveEvent(5, 'host.created', $payload('host', 7)));
$t->check('no image.view: no image event', !Matcher::ownerMayReceiveEvent(5, 'image.created', $payload('image', 5)));
$t->check('no snapin.view: no snapin event', !Matcher::ownerMayReceiveEvent(5, 'snapin.created', $payload('snapin', 5)));
$t->check('snapin.view without host.view: no host event', !Matcher::ownerMayReceiveEvent(6, 'host.created', $payload('host', 7)));
$t->check('an owner that no longer exists gets nothing', !Matcher::ownerMayReceiveEvent(9, 'host.created', $payload('host', 7)));
$t->check('owner id 0 gets nothing', !Matcher::ownerMayReceiveEvent(0, 'host.created', $payload('host', 7)));

// A payload without the object id fails closed.
$t->check('no payload: nothing', !Matcher::ownerMayReceiveEvent(1, 'host.created', null));
$t->check('no object id: nothing', !Matcher::ownerMayReceiveEvent(1, 'host.created', ['data' => []]));
$t->check('object id 0: nothing', !Matcher::ownerMayReceiveEvent(1, 'host.created', $payload('host', 0)));
$t->check('the id of another class is not the id', !Matcher::ownerMayReceiveEvent(1, 'image.created', $payload('host', 7)));

// A policy with no objectInScope callable: every object is out of scope for a
// limited owner, and an unrestricted owner is not affected.
Matcher::$policy = $base;
$t->check('no objectInScope callable: a limited owner gets nothing', !Matcher::ownerMayReceiveEvent(2, 'host.updated', $payload('host', 7)));
$t->check('no objectInScope callable: an unrestricted owner still gets the event', Matcher::ownerMayReceiveEvent(1, 'host.updated', $payload('host', 7)));

// Task events and webhook.test behave as before.
Matcher::$policy = $withScope;
$task = static function ($host) {
    return ['id' => 'x', 'type' => 'task.failed', 'occurredAt' => 'now', 'data' => ['taskID' => 1, 'hostID' => $host, 'taskTypeID' => 1, 'stateID' => 5]];
};
$t->check('task event: unrestricted owner', Matcher::ownerMayReceiveEvent(1, 'task.failed', $task(7)));
$t->check('task event: limited owner, host in scope', Matcher::ownerMayReceiveEvent(2, 'task.completed', $task(7)));
$t->check('task event: limited owner, host out of scope', !Matcher::ownerMayReceiveEvent(2, 'task.completed', $task(8)));
$t->check('task event: hostless goes to unrestricted and unscoped owners only', Matcher::ownerMayReceiveEvent(1, 'task.canceled', $task(null)) && Matcher::ownerMayReceiveEvent(4, 'task.canceled', $task(null)) && !Matcher::ownerMayReceiveEvent(2, 'task.canceled', $task(null)));
$t->check('task event: no webhook.view gets nothing', !Matcher::ownerMayReceiveEvent(3, 'task.failed', $task(7)));
$t->check('task event: no host.view is not needed', Matcher::ownerMayReceiveEvent(5, 'task.failed', $task(null)) === Matcher::ownerMayReceive(5, null));
$t->check('webhook.test: webhook.view is enough', Matcher::ownerMayReceiveEvent(5, 'webhook.test', ['data' => ['endpoint' => 3]]) && !Matcher::ownerMayReceiveEvent(3, 'webhook.test', ['data' => ['endpoint' => 3]]) && !Matcher::ownerMayReceiveEvent(9, 'webhook.test', null));

// An empty event list still matches every name, the nine included.
foreach (EntityEvents::WIRE_NAMES as $wire) {
    $t->check("an empty list matches $wire", Matcher::eventMatches([], $wire));
}
$t->check('a list that names host.created does not match image.created', Matcher::eventMatches(['host.created'], 'host.created') && !Matcher::eventMatches(['host.created'], 'image.created'));

$t->finish();
