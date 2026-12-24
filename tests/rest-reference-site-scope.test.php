<?php
/**
 * A REST body may name only objects the caller may see (#2295).
 *
 * A create, edit or join can reference another object by id: a hostID, a
 * groupID, a hosts list. Those ids used to be written as sent, so a user
 * scoped to one site could attach rows to another site's hosts. And an
 * edit's hosts list is the whole new membership, so the same user editing
 * a group removed every member they could not see.
 *
 * This pins Route's checks against a site-scoped fixture: user 3 is in
 * site 7, which holds hosts 1 and 2. Host 9 is in another site.
 *
 * Usage: php tests/rest-reference-site-scope.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('rest-reference-site-scope');
$db = FogTestHarness::fakeDb();

use FOG\Auth\SiteScope;
use FOG\Items\Group;
use FOG\Items\GroupAssociation;
use FOG\Items\ScheduledTask;
use FOG\Items\User;

$t = new FogChecks();

// The site tables, answered the way plugin-list-scope-events.test.php
// answers them: two sites, no catch-all, user 3 in site 7, hosts 1 and 2
// in it.
$members = [1, 2];
$db->responder = function ($sql, $params) use ($members) {
    if (false !== strpos($sql, 'IS NOT NULL AND `s`.`siteID` IN (')) {
        return ['cnt' => 0];
    }
    if (false !== strpos($sql, 'FROM `sites`')) {
        return ['cnt' => 2];
    }
    if (false !== strpos($sql, 'FROM `siteUserMembers` WHERE')) {
        return 3 === (int)($params['uid'] ?? 0) ? [['siteID' => 7]] : [];
    }
    if (false !== strpos($sql, 'siteHostMembers')) {
        if (isset($params['oid'])) {
            return ['cnt' => in_array((int)$params['oid'], $members, true) ? 1 : 0];
        }
        return array_map(
            function ($id) {
                return ['oid' => $id];
            },
            $members
        );
    }
    return null;
};

$user = (new User())->set('id', 3)->set('name', 'scoped');
foreach (['FOGBase', 'Authorization'] as $cls) {
    FogTestHarness::setStatic($cls, 'FOGUser', $user);
}

/**
 * Run one Route helper as user 3 with the given permissions.
 *
 * @param array  $perms  the permissions user 3 holds
 * @param string $method the Route method
 * @param array  $args   its arguments
 *
 * @return mixed the result, or the caught exception
 */
function asUser(array $perms, $method, array $args)
{
    FogTestHarness::setStatic('Authorization', '_permCache', [3 => $perms]);
    SiteScope::forgetCaches();
    try {
        return FogTestHarness::callStatic('RouteEntityWrite', $method, $args);
    } catch (\Exception $e) {
        return $e;
    }
}

/**
 * Whether a result is the 404 refusal.
 *
 * @param mixed $result an asUser() result
 *
 * @return bool
 */
function refRefused($result)
{
    return $result instanceof \Exception && 404 === $result->getCode();
}

$scoped = ['host.edit', 'group.edit', 'groupassociation.create'];

// The check itself.
$t->check(
    'a host in the caller\'s site is accepted',
    null === asUser($scoped, '_assertReferencesInScope', ['host', [1, 2]])
);
$t->check(
    'a host in another site is refused with 404',
    refRefused(asUser($scoped, '_assertReferencesInScope', ['host', [1, 9]]))
);
$t->check(
    'an unrestricted caller may reference any host',
    null === asUser(['*'], '_assertReferencesInScope', ['host', [9]])
);

// Which field names which node.
$t->check(
    'hostID names a host',
    'host' === asUser($scoped, '_referenceNode', ['groupassociation', 'hostID', (object)[]])
);
$t->check(
    'a group scheduled task keeps a group id in hostID',
    'group' === asUser($scoped, '_referenceNode', ['scheduledtask', 'hostID', (object)['isGroupTask' => 1]])
);
$t->check(
    'a host scheduled task keeps a host id in hostID',
    'host' === asUser($scoped, '_referenceNode', ['scheduledtask', 'hostID', (object)['isGroupTask' => 0]])
);
$t->check(
    'a field that names no scoped node is not checked',
    null === asUser($scoped, '_referenceNode', ['image', 'osID', (object)[]])
);
$t->check(
    'imageID names an image',
    'image' === asUser($scoped, '_referenceNode', ['host', 'imageID', (object)[]])
);
$t->check(
    'the image of a multicast session names an image',
    'image' === asUser($scoped, '_referenceNode', ['multicastsession', 'image', (object)[]])
);
$t->check(
    'image names one in no other class',
    null === asUser($scoped, '_referenceNode', ['host', 'image', (object)[]])
);
$t->check(
    'the quick registration image setting names an image',
    'image' === asUser($scoped, '_referenceNode', ['setting', 'value', (object)['name' => 'fog_quickreg_img_id']])
);
$t->check(
    'another setting names none',
    null === asUser($scoped, '_referenceNode', ['setting', 'value', (object)['name' => 'FOG_WEB_ROOT']])
);

// The create path, through the real field loop.
$classVars = FogTestHarness::callStatic('RouteRead', '_classVars', ['GroupAssociation']);
$t->check(
    'POST groupassociation with another site\'s hostID is refused',
    refRefused(asUser($scoped, '_applyCreateFields', [
        new GroupAssociation(), 'groupassociation', $classVars,
        (object)['hostID' => 9, 'groupID' => 0],
    ]))
);
$t->check(
    'POST groupassociation with an in-scope hostID goes through',
    // No exception, and no field refused (#3294).
    [] === asUser($scoped, '_applyCreateFields', [
        new GroupAssociation(), 'groupassociation', $classVars,
        (object)['hostID' => 1, 'groupID' => 0],
    ])
);

// The edit path: only a CHANGED reference is checked.
$stored = (new GroupAssociation())->set('id', 4)->set('hostID', 9)->set('groupID', 0);
$t->check(
    'an edit that re-sends a stored out-of-scope hostID is not refused',
    null === asUser($scoped, '_applyEditFields', [
        $stored, 'groupassociation', $classVars, (object)['hostID' => 9],
    ])
);
$stored = (new GroupAssociation())->set('id', 4)->set('hostID', 1)->set('groupID', 0);
$t->check(
    'an edit that changes hostID to another site\'s host is refused',
    refRefused(asUser($scoped, '_applyEditFields', [
        $stored, 'groupassociation', $classVars, (object)['hostID' => 9],
    ]))
);

// The add-only lists: create and both joins.
$t->check(
    'a hosts list with another site\'s host is refused',
    refRefused(asUser($scoped, '_assertListsInScope', [(object)['hosts' => [1, 9]]]))
);
$t->check(
    'a hosts list of visible hosts goes through',
    null === asUser($scoped, '_assertListsInScope', [(object)['hosts' => [1, 2]]])
);

// The edit diff never removes a member the caller cannot see.
$t->check(
    'a scoped caller sees only its own members of a group',
    [1, 2] === asUser($scoped, '_visibleMembers', ['host', [1, 2, 9]])
);
$t->check(
    'an unrestricted caller sees every member',
    [1, 2, 9] === asUser(['*'], '_visibleMembers', ['host', [1, 2, 9]])
);

// A scheduled task: flipping isGroupTask turns the stored hostID into a
// host reference without sending hostID. Stored: group task on id 9.
$stClassVars = FogTestHarness::callStatic('RouteRead', '_classVars', ['ScheduledTask']);
$stored = (new ScheduledTask())->set('id', 6)->set('isGroupTask', 1)->set('hostID', 9);
$t->check(
    'flipping isGroupTask onto another site\'s host is refused',
    refRefused(asUser($scoped, '_applyEditFields', [
        $stored, 'scheduledtask', $stClassVars, (object)['isGroupTask' => 0],
    ]))
);

// A null isGroupTask is skipped by the edit, so the stored group flag
// still holds and hostID is checked as a group: group 9 is out of scope.
$stored = (new ScheduledTask())->set('id', 6)->set('isGroupTask', 1)->set('hostID', 1);
$t->check(
    'a null isGroupTask does not turn a group task\'s hostID into a host',
    'group' === asUser($scoped, '_referenceNode', [
        'scheduledtask', 'hostID', (object)['isGroupTask' => null], $stored,
    ])
);

// Only whole numbers. 5.9 would be checked as 5 and stored as 6.
foreach (['5.9' => '5.9', 'an array' => [1]] as $label => $value) {
    $r = asUser($scoped, '_applyCreateFields', [
        new GroupAssociation(), 'groupassociation', $classVars,
        (object)['hostID' => $value, 'groupID' => 0],
    ]);
    $t->check(
        "a hostID of $label is refused with 400",
        $r instanceof \Exception && 400 === $r->getCode()
    );
}

// An unrestricted caller sees no change: no 400 for the same values.
foreach (['5.9' => '5.9', 'true' => true] as $label => $value) {
    $t->check(
        "an unrestricted caller's hostID of $label is not refused",
        null === asUser(['*'], '_assertReferencesInScope', ['host', [$value]])
    );
}

// AgentWake keeps host ids in targetID and senderID.
$t->check(
    'agentwake targetID names a host',
    'host' === asUser($scoped, '_referenceNode', ['agentwake', 'targetID', (object)[]])
);

// A refused edit writes nothing: the group arm adds snapins before it
// reaches hosts, so the hosts check has to run first.
$group = (new Group())->set('id', 5)->set('hosts', [1])->set('snapins', []);
$logStart = count($db->log);
$r = asUser($scoped, '_applyEditAssociations', [
    $group, 'group', (object)['snapins' => [3], 'hosts' => [1, 9]], 5,
]);
$writes = array_filter(
    array_slice($db->log, $logStart),
    function ($sql) {
        return (bool)preg_match('/^\s*(INSERT|UPDATE|DELETE)/i', $sql);
    }
);
$t->check('an edit adding another site\'s host is refused', refRefused($r));
$t->check('the refused edit wrote nothing', 0 === count($writes));

$t->finish();
