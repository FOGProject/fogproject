<?php
/**
 * The iPXE side of a boot PIN: what the menu says and does with one.
 *
 * #2213. Runs the REAL IpxeBootMenu::bootPin() against a fake database, with
 * the two records a PIN stands for handed in through _pinParties(). It reads
 * the script that comes out and the audit rows that go in:
 *
 *   - a wrong PIN is refused, audited as denied, and the PIN variable cleared;
 *   - an empty entry is refused and not counted;
 *   - six wrong PINs lock the client, and the locked answer is audited with
 *     the key;
 *   - a right PIN is answered with the confirm menu, and creates no task;
 *   - the confirm post joins as the REQUESTER, with a bootpin.used audit row;
 *   - a requester who lost the permission, or a session that ended, is
 *     refused plainly and is not counted as a wrong PIN;
 *   - the confirm menu cannot be made to run a command by a session name.
 *
 * The history row of a used PIN says how it ended: an image PIN reads "used to
 * deploy by host" only when the task exists, and a refusal or a failure says
 * so. The texts of a session PIN are pinned too.
 *
 * Usage: php tests/boot-pin-menu.test.php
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

use FOG\Boot\IpxeBootMenu;
use FOG\Exception\DeployRefused;
use FOG\Items\Host;
use FOG\Items\Image;
use FOG\Items\MulticastSession;
use FOG\Items\OS;
use FOG\Items\User;

require __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('boot-pin-menu');
$db = FogTestHarness::fakeDb();
$t = new FogChecks();

/**
 * A registered host, no database behind it.
 */
class MenuPinHost extends Host
{
    public function isValid()
    {
        return true;
    }

    public function get($key = '')
    {
        return '';
    }
}

/**
 * A requester whose permissions the test sets.
 */
class MenuPinUser extends User
{
    /** @var bool */
    public $valid = true;
    /** @var bool */
    public $apiOnly = false;

    public function isValid()
    {
        return $this->valid;
    }

    public function isAPIOnly()
    {
        return $this->apiOnly;
    }

    public function get($key = '')
    {
        return 'name' === $key ? 'tech.admin' : (('id' === $key) ? 5 : '');
    }
}

/**
 * The session's image.
 */
class MenuPinImage extends Image
{
    public function get($key = '')
    {
        return 'name' === $key ? 'win11 base (v2)' : '';
    }
}

/**
 * A session the test sets the name and state of.
 */
class MenuPinSession extends MulticastSession
{
    /** @var string */
    public $sessName = 'Lab 3 morning';
    /** @var bool */
    public $open = true;
    /** @var int */
    public $shut = 0;
    /** @var int|string the archived generation, '' for Current */
    public $generation = '';

    public function isValid()
    {
        return true;
    }

    public function isJoinable()
    {
        return $this->open;
    }

    public function get($key = '')
    {
        $map = [
            'name' => $this->sessName,
            'stateID' => 1,
            'shutdown' => $this->shut,
            'archiveGeneration' => $this->generation,
            'id' => 12
        ];
        return $map[$key] ?? '';
    }

    public function getImage()
    {
        return new MenuPinImage();
    }
}

/**
 * The OS an image names.
 */
class MenuPinOS extends OS
{
    /** @var string */
    public $osName = 'Windows 11';

    public function get($key = '')
    {
        return 'name' === $key ? $this->osName : '';
    }
}

/**
 * The image an image PIN names, with what the test varies.
 */
class MenuPinDeployImage extends Image
{
    /** @var bool */
    public $exists = true;
    /** @var int */
    public $enabled = 1;
    /** @var string */
    public $imgName = 'win11 base (v2)';
    /** @var string */
    public $osName = 'Windows 11';
    /** @var string */
    public $engine = 'partclone';

    public function isValid()
    {
        return $this->exists;
    }

    public function get($key = '')
    {
        $map = [
            'name' => $this->imgName,
            'id' => 21,
            'engine' => $this->engine,
            'isEnabled' => $this->enabled
        ];
        return $map[$key] ?? '';
    }

    public function getOS()
    {
        $os = new MenuPinOS();
        $os->osName = $this->osName;
        return $os;
    }

    /**
     * A single-disk image type, for the disk-select decision (#2640).
     *
     * @return MenuPinImageType
     */
    public function getImageType()
    {
        return new MenuPinImageType();
    }
}

/**
 * The image type of MenuPinDeployImage: a single-disk image.
 */
class MenuPinImageType
{
    public function get($key = '')
    {
        return 'type' === $key ? 'n' : '';
    }
}

/**
 * A registered host that records the task it is given and every write to it.
 */
class MenuPinDeployHost extends Host
{
    /** @var array the arguments of each createImagePackage() call */
    public $calls = [];
    /** @var array every set() call, as [key, value] */
    public $writes = [];
    /** @var bool */
    public $valid = true;
    /** @var bool */
    public $pending = false;
    /** @var string a message createImagePackage() throws, or '' for none */
    public $throws = '';
    /** @var \Throwable|null what createImagePackage() throws, if not null */
    public $error = null;
    /** @var bool */
    public $maintenance = false;

    public function isValid()
    {
        return $this->valid;
    }

    public function isMaintenanceOnly(): bool
    {
        return $this->maintenance;
    }

    public function get($key = '')
    {
        if ('pending' === $key) {
            return $this->pending;
        }
        if ('id' === $key) {
            return 31;
        }
        // The host's own assigned image, which must stay what it is.
        return 'imageID' === $key ? 77 : '';
    }

    public function set($key, $value = '')
    {
        $this->writes[] = [$key, $value];
        return $this;
    }

    /**
     * Forgets the recorded calls and writes. A method, so a static analyzer
     * does not narrow the property to the literal it was last set to.
     *
     * @return void
     */
    public function forget()
    {
        $this->calls = [];
        $this->writes = [];
    }

    public function createImagePackage(
        $TaskType,
        $taskName = '',
        $shutdown = false,
        $debug = false,
        $deploySnapins = false,
        $isGroupTask = false,
        $username = '',
        $passreset = '',
        $sessionjoin = false,
        $wol = false,
        $bypassbitlocker = false,
        $snapinAbortOnFailure = false,
        $sessExpected = 0,
        $sessMaxwait = 0,
        $cancelSnapins = false,
        $family = 0,
        $imageID = 0,
        $taskImageID = 0,
        $diskSelect = false,
        $firmwareFirst = false,
        ?int $archiveGeneration = null,
        ?callable $guard = null,
        ?int $biosProfileRevisionID = null
    ) {
        $this->calls[] = func_get_args();
        if ('' !== $this->throws) {
            throw new \Exception($this->throws);
        }
        if (null !== $this->error) {
            throw $this->error;
        }
        return '';
    }
}

/**
 * A task type row, as Route::getItem() hands one back.
 */
class MenuPinTaskType
{
    /** @var int */
    public $id = 1;
}

/**
 * The menu, with the joins recorded and the records handed in.
 */
class MenuPinMenu extends IpxeBootMenu
{
    /** @var array */
    public $joins = [];
    /** @var bool whether multijoin() answers that the machine joined */
    public $joined = true;
    /** @var MenuPinUser */
    public $requester;
    /** @var MenuPinSession */
    public $session;
    /** @var MenuPinDeployImage */
    public $image;
    /** @var array the arguments of each falseTasking() call */
    public $falseCalls = [];
    /** @var bool whether falseTasking() is the real one */
    public $realFalse = false;
    /** @var bool whether the task type row is missing */
    public $noType = false;
    /** @var \Closure|null runs after the PIN is resolved */
    public $onParties;
    /** @var \Closure|null what the stubbed falseTasking() does */
    public $onFalse;
    /** @var \Closure|null what the stubbed multijoin() does */
    public $onJoin;

    /**
     * Calls a method of the menu that the real join or deploy calls, private
     * ones too.
     *
     * @param string $method  the method
     * @param mixed  ...$args its arguments
     *
     * @return void
     */
    public function inner($method, ...$args)
    {
        $m = new \ReflectionMethod(IpxeBootMenu::class, $method);
        $m->setAccessible(true);
        $m->invoke($this, ...$args);
    }

    public function multijoin($msid, $username = null, $userID = null)
    {
        $this->joins[] = [$msid, $username, $userID];
        if ($this->onJoin) {
            ($this->onJoin)($this);
        }
        return $this->joined;
    }

    public function falseTasking(
        $mc = false,
        $Image = false,
        $username = null,
        $askDisk = true
    ) {
        if ($this->realFalse) {
            return parent::falseTasking($mc, $Image, $username, $askDisk);
        }
        $this->falseCalls[] = [$mc, $Image, $username, $askDisk];
        if ($this->onFalse) {
            ($this->onFalse)($this);
        }
        return true;
    }

    protected function _pinParties(array $row)
    {
        return [$this->requester, $this->session];
    }

    protected function _pinImageParties(array $row)
    {
        if ($this->onParties) {
            ($this->onParties)();
        }
        return [$this->requester, $this->image];
    }

    protected function _taskTypeItem($id)
    {
        return $this->noType ? null : new MenuPinTaskType();
    }
}

/**
 * A hook manager that answers OBJECT_SCOPE_CHECK for the image ids it holds
 * as out of scope, as a site plugin would, and ignores every other event.
 */
class MenuPinHooks
{
    /** @var array image ids the requester may not see */
    public $hidden = [];
    /** @var array host ids the requester may not see (#2641) */
    public $hiddenHosts = [];
    /** @var array each host scope question, as [id, userID] (#2641) */
    public $hostAsked = [];

    /**
     * Forgets the host scope questions. A method, so a static analyzer
     * does not narrow the property to the literal it was last set to.
     *
     * @return void
     */
    public function forgetAsked()
    {
        $this->hostAsked = [];
    }

    /**
     * Were the host scope questions exactly these?
     *
     * @param array $expected each [id, userID]
     *
     * @return bool
     */
    public function askedIs(array $expected)
    {
        return $expected === $this->hostAsked;
    }

    public function processEvent($event, $arguments = [])
    {
        if ('OBJECT_SCOPE_CHECK' === $event && 'host' === $arguments['node']) {
            $this->hostAsked[] = [$arguments['id'], $arguments['userID']];
            if (in_array((int)$arguments['id'], $this->hiddenHosts, true)) {
                $arguments['allowed'] = false;
            }
            return;
        }
        if ('OBJECT_SCOPE_CHECK' === $event
            && in_array((int)$arguments['id'], $this->hidden, true)
        ) {
            $arguments['allowed'] = false;
        }
    }
}

/**
 * The pieces bootPin() reads and writes, in memory.
 */
class MenuPinWorld
{
    /** @var array hash => PIN row */
    public $pins = [];
    /** @var array key => ['count' => int, 'until' => ?string] */
    public $fails = [];
    /** @var array bound values of each audit row written */
    public $audit = [];

    /**
     * Sets one property. A method, so a static analyzer does not narrow the
     * property to the literal and then call every later read a constant.
     *
     * @param string $name  the property
     * @param mixed  $value its new value
     *
     * @return void
     */
    public function setField($name, $value)
    {
        $this->$name = $value;
    }
}

$world = new MenuPinWorld();
$db->responder = function ($sql, $p) use ($world) {
    $p = (array)$p;
    if (false !== strpos($sql, 'INSERT INTO `auditLog`')) {
        // With an id it is an update of the row just written.
        if (isset($p[':alID_insert'])) {
            array_pop($world->audit);
        }
        $world->audit[] = $p;
        return [];
    }
    if (0 === strpos($sql, 'SELECT `bpfKey` FROM `bootPinFailures`')) {
        $r = $world->fails[$p[':key']] ?? null;
        return $r && null !== $r['until'] && $r['until'] > $p[':now']
            ? ['bpfKey' => $p[':key']]
            : [];
    }
    if (0 === strpos($sql, 'SELECT `bpID`,`bpScope`')) {
        // The scope is part of the lookup, as it is in the real SQL.
        $row = $world->pins[$p[':hash']] ?? [];
        // bpUnattended comes back only when the SELECT names it, as a real
        // server would answer, so a resolve() that stops reading it makes
        // every PIN interactive and the unattended checks below fail.
        if (false === strpos($sql, '`bpUnattended`')) {
            unset($row['bpUnattended']);
        }
        return $row && $row['bpScope'] === $p[':scope'] ? $row : [];
    }
    if (0 === strpos($sql, 'INSERT INTO `bootPinFailures`')
        && false !== strpos($sql, 'ON DUPLICATE KEY UPDATE')
    ) {
        // Every attempt here is inside one window, so counting and locking
        // is all that matters. The window and the SQL are the store test's.
        $r = $world->fails[$p[':key']] ?? ['count' => 0, 'until' => null];
        $r['count']++;
        if ($r['count'] >= $p[':limit']) {
            $r['until'] = $p[':until'];
        }
        $world->fails[$p[':key']] = $r;
        return [];
    }
    return null;
};

/**
 * Makes a live PIN row in the fake.
 *
 * @param string $pin        the digits
 * @param string $scope      session or image
 * @param int    $target     the session or image id
 * @param int    $unattended the stored bpUnattended, 0 or 1 (#2639)
 *
 * @return void
 */
function livePin($pin, $scope = 'session', $target = 12, $unattended = 0)
{
    global $world;
    $world->pins[hash('sha256', $pin)] = [
        'bpID' => 9,
        'bpScope' => $scope,
        'bpTargetID' => $target,
        'bpCreatedBy' => 5,
        'bpExpires' => '2099-01-01 00:00:00',
        'bpUnattended' => $unattended
    ];
}

/**
 * Runs bootPin() as one POST and returns the script it printed.
 *
 * @param array  $post the posted fields
 * @param object $menu the menu under test
 * @param string $ip   the client address
 *
 * @return string
 */
function postPin(array $post, $menu, $ip = '10.0.0.1')
{
    $_POST = $post + ['mac0' => $GLOBALS['postMac']];
    $_GET = [];
    FogTestHarness::setStatic('FOGBase', 'remoteaddr', $ip);
    ob_start();
    $menu->bootPin();
    return (string)ob_get_clean();
}

/**
 * A menu whose requester and session are in good order.
 *
 * @return MenuPinMenu
 */
function newMenu()
{
    $m = (new \ReflectionClass(MenuPinMenu::class))
        ->newInstanceWithoutConstructor();
    $p = new \ReflectionProperty(IpxeBootMenu::class, '_booturl');
    $p->setAccessible(true);
    $p->setValue($m, 'http://fog.test/fog');
    $m->requester = new MenuPinUser();
    $m->session = new MenuPinSession();
    $m->image = new MenuPinDeployImage();
    return $m;
}

/**
 * The audit rows of one type.
 *
 * @param string $type the Audit type
 *
 * @return array each row's bound values
 */
function auditRows($type)
{
    global $world;
    return array_values(array_filter($world->audit, function ($r) use ($type) {
        return in_array($type, $r, true);
    }));
}

/**
 * Do any of a row's values contain this text?
 *
 * @param array  $row  the bound values
 * @param string $text the text
 *
 * @return bool
 */
function rowHas(array $row, $text)
{
    foreach ($row as $v) {
        if (false !== strpos((string)$v, $text)) {
            return true;
        }
    }
    return false;
}

/**
 * Sets the permissions user 5, the requester, holds.
 *
 * @param array $perms permission strings
 *
 * @return void
 */
function setPerms(array $perms)
{
    FogTestHarness::setStatic('Authorization', '_permCache', [5 => $perms]);
    // The registry reads the task type ids off the server; can() refuses a
    // tasktype.<id> the registry does not list.
    FogTestHarness::setStatic(
        'Authorization',
        '_taskTypes',
        [1 => 'Deploy', 8 => 'Multi-Cast']
    );
}
setPerms(['task.task', 'tasktype.8']);

FogTestHarness::setStatic('FOGBase', 'Host', new MenuPinHost());
$postMac = 'AA:BB:CC:DD:EE:01';

// ---------------------------------------------------------------------------
// Wrong, empty, locked.
// ---------------------------------------------------------------------------
$out = postPin(['bootpin' => '', 'sessionPinJoin' => 1], newMenu());
$t->check('an empty entry asks again', false !== strpos($out, 'echo Enter the PIN.'));
$t->check('and clears the PIN variable', false !== strpos($out, 'clear bootpin'));
$t->check('and counts nothing', 0 === count($world->fails));
$t->check('and writes no audit row', 0 === count($world->audit));

$out = postPin(['bootpin' => '111111', 'sessionPinJoin' => 1], newMenu());
$t->check('a wrong PIN says so', false !== strpos($out, 'echo That PIN is not valid.'));
$t->check('and clears the PIN variable', false !== strpos($out, 'clear bootpin'));
$t->check('and does not print the PIN', false === strpos($out, '111111'));
$rej = auditRows('bootpin.rejected');
$t->check('and audits one bootpin.rejected row', 1 === count($rej));
$t->check(
    'denied, from the boot-pin source',
    1 === count($rej) && in_array('denied', $rej[0], true)
    && in_array('boot-pin', $rej[0], true)
);
$t->check(
    'the rejected row names the MAC and not the PIN',
    1 === count($rej) && rowHas($rej[0], 'aa:bb:cc:dd:ee:01')
    && !rowHas($rej[0], '111111')
);

for ($i = 0; $i < 4; $i++) {
    postPin(['bootpin' => '111111', 'sessionPinJoin' => 1], newMenu());
}
$out = postPin(['bootpin' => '111111', 'sessionPinJoin' => 1], newMenu());
$t->check('the 6th attempt is answered as locked out', false !== strpos($out, 'Too many wrong PINs'));
$locked = auditRows('bootpin.rejected');
$last = end($locked);
$t->check(
    'the locked audit row names the key',
    is_array($last) && rowHas($last, 'locked out: ip:10.0.0.1')
);
livePin('424242');
$out = postPin(['bootpin' => '424242', 'sessionPinJoin' => 1], newMenu());
$t->check(
    'a locked client is refused even with a right PIN',
    false !== strpos($out, 'Too many wrong PINs') && false === strpos($out, 'menu Join')
);

// ---------------------------------------------------------------------------
// A right PIN, from another client: confirm, then join.
// ---------------------------------------------------------------------------
$postMac = 'AA:BB:CC:DD:EE:02';
$world->setField('audit', []);
$menu = newMenu();
$out = postPin(['bootpin' => '424242', 'sessionPinJoin' => 1], $menu, '10.0.0.7');
$t->check('a right PIN gets the confirm menu', false !== strpos($out, 'menu Join this multicast session?'));
$t->check('no task is made yet', 0 === count($menu->joins));
$t->check('and nothing is audited as used yet', 0 === count(auditRows('bootpin.used')));
$lines = explode("\n", rtrim($out));
$t->check('the confirm names the session, as a menu gap', in_array('item --gap Multicast session: Lab 3 morning', $lines, true));
$t->check('and the image', in_array('item --gap Image: win11 base (v2)', $lines, true));
$t->check('and Reboot after the deploy', in_array('item --gap After the deploy: Reboot', $lines, true));
$menuAt = array_search('menu Join this multicast session?', $lines, true);
$firstChoice = array_search('item --key j pinjoin Join', $lines, true);
$gapAts = array_keys(preg_grep('/^item --gap/', $lines));
$t->check(
    'every fact is INSIDE the menu: after `menu`, before the first choosable item',
    false !== $menuAt && false !== $firstChoice && 4 === count($gapAts)
    && min($gapAts) > $menuAt && max($gapAts) < $firstChoice
);
$t->check(
    'and none is an echo, which `menu` would clear off the screen',
    0 === count(preg_grep('/^echo (Multicast session|Image|After the deploy)/', $lines))
);
$t->check('Join is the default choice', in_array('choose --default pinjoin pinchoice || goto pinback', $lines, true));
$joinAt = array_search(':pinjoin', $lines, true);
$backAt = array_search(':pinback', $lines, true);
$bootAt = array_search(':bootme', $lines, true);
$t->check(
    'the script has :pinjoin, :pinback and :bootme in that order',
    false !== $joinAt && $joinAt < $backAt && $backAt < $bootAt
);
$joinBlock = array_slice($lines, (int)$joinAt, (int)$backAt - (int)$joinAt);
$backBlock = array_slice($lines, (int)$backAt, (int)$bootAt - (int)$backAt);
$t->check(
    'Join re-posts the PIN with the confirm flag',
    in_array('param bootpin ${bootpin}', $joinBlock, true)
    && in_array('param sessionPinConfirm 1', $joinBlock, true)
);
$t->check('the script posts no username or password', 0 === count(preg_grep('/username|password/', $lines)));
$t->check('Join goes to :bootme', in_array('goto bootme', $joinBlock, true));
$t->check('Back clears the PIN', in_array('clear bootpin', $backBlock, true));
$t->check(
    'Back posts no PIN and no confirm flag',
    0 === count(preg_grep('/bootpin|sessionPinConfirm/', array_diff($backBlock, ['clear bootpin', ':pinback'])))
);
$t->check(
    'both blocks post the MAC and the arch',
    in_array('param mac0 ${net0/mac}', $joinBlock, true)
    && in_array('param mac0 ${net0/mac}', $backBlock, true)
    && in_array('param arch ${arch}', $joinBlock, true)
    && in_array('param arch ${arch}', $backBlock, true)
);
$t->check(
    'the script ends with the chain to boot.php',
    'chain -ar http://fog.test/fog/ipxe/boot.php##params' === end($lines)
);
$t->check('the PIN is not printed', false === strpos($out, '424242'));

$menu = newMenu();
$menu->session->shut = 1;
$out = postPin(['bootpin' => '424242', 'sessionPinJoin' => 1], $menu, '10.0.0.7');
$t->check('a session set to shut down says Shutdown', false !== strpos($out, 'item --gap After the deploy: Shutdown'));

// The name is typed by whoever made the session. It must not carry a command.
$menu = newMenu();
$menu->session->sessName = "evil\necho pwned && chain http://x/a || \${username}";
$out = postPin(['bootpin' => '424242', 'sessionPinJoin' => 1], $menu, '10.0.0.7');
$nameLines = preg_grep('/^item --gap Multicast session:/', explode("\n", $out));
$t->check(
    'a session name cannot add a line, a command separator or a variable',
    1 === count($nameLines)
    && 1 === preg_match(
        '/^item --gap Multicast session: [A-Za-z0-9 ._()+,@-]*$/',
        (string)reset($nameLines)
    )
    && 0 === count(preg_grep('/^echo pwned/', explode("\n", $out)))
    && false === strpos($out, 'chain http://x/a')
    && false === strpos($out, '${username}')
);

// Confirm: joins as the requester.
$world->setField('audit', []);
$menu = newMenu();
$out = postPin(['bootpin' => '424242', 'sessionPinConfirm' => 1], $menu, '10.0.0.7');
$t->check('the confirm post joins once', 1 === count($menu->joins));
$t->check('the join is for the PIN\'s session', 12 === ($menu->joins[0][0] ?? 0));
$t->check('and runs as the requester, not as a typed username', 'tech.admin' === ($menu->joins[0][1] ?? ''));
$t->check('and is scoped as the requester (id 5), for the session image (#2641)', 5 === ($menu->joins[0][2] ?? null));
$t->check('the PIN variable is cleared before the join', false !== strpos($out, 'clear bootpin'));
$used = auditRows('bootpin.used');
$t->check('one bootpin.used audit row', 1 === count($used));
$t->check(
    'created by the requester, from the boot-pin source, naming the MAC',
    1 === count($used) && in_array('tech.admin', $used[0], true)
    && in_array('boot-pin', $used[0], true)
    && rowHas($used[0], 'aa:bb:cc:dd:ee:02')
);
// The join itself can still refuse, for example an archived session of
// another image than the host's.
$world->setField('audit', []);
$menu = newMenu();
$menu->joined = false;
postPin(['bootpin' => '424242', 'sessionPinConfirm' => 1], $menu, '10.0.0.7');
$t->check(
    'a refused join writes no second row (its outcome: archived-multicast-form-post-db)',
    1 === count($menu->joins) && 0 === count(auditRows('bootpin.rejected'))
    && 1 === count(auditRows('bootpin.used'))
);
$world->setField('audit', []);
$menu = newMenu();
postPin(['bootpin' => '424242', 'sessionPinConfirm' => 1], $menu, '10.0.0.7');
$t->check('and the PIN still works for the next host', 1 === count($menu->joins) && 1 === count(auditRows('bootpin.used')));

// An archived session: the technician reads which generation the PIN opens.
$menu = newMenu();
$menu->session->generation = 0;
$out = postPin(['bootpin' => '424242', 'sessionPinJoin' => 1], $menu, '10.0.0.7');
$t->check(
    'the confirm names the generation of an archived session',
    in_array('item --gap Image: win11 base (v2), archived generation 0', explode("\n", $out), true)
);

// ---------------------------------------------------------------------------
// Use-time refusals after the hash matched: plain, and not counted.
// ---------------------------------------------------------------------------
$before = $world->fails['ip:10.0.0.7']['count'] ?? 0;
$world->setField('audit', []);
// The real Authorization::can(), over a permission cache the test fills.
setPerms(['tasktype.8']);
$menu = newMenu();
$out = postPin(['bootpin' => '424242', 'sessionPinConfirm' => 1], $menu, '10.0.0.7');
$t->check('a requester who lost task.task is refused', false !== strpos($out, 'may no longer start multicast tasks'));
$t->check('and nothing is joined', 0 === count($menu->joins));

setPerms(['task.task']);
$menu = newMenu();
$out = postPin(['bootpin' => '424242', 'sessionPinConfirm' => 1], $menu, '10.0.0.7');
$t->check('a requester who lost the Multi-Cast task type is refused', false !== strpos($out, 'may no longer start multicast tasks') && 0 === count($menu->joins));
setPerms(['task.task', 'tasktype.8']);

$menu = newMenu();
$menu->requester->valid = false;
$out = postPin(['bootpin' => '424242', 'sessionPinConfirm' => 1], $menu, '10.0.0.7');
$t->check(
    'a requester who was deleted is refused',
    false !== strpos($out, 'may no longer start multicast tasks') && 0 === count($menu->joins)
);

$menu = newMenu();
$menu->session->open = false;
$out = postPin(['bootpin' => '424242', 'sessionPinConfirm' => 1], $menu, '10.0.0.7');
$t->check(
    'a session that can no longer be joined is refused',
    false !== strpos($out, 'That session can no longer be joined.') && 0 === count($menu->joins)
);

$menu = newMenu();
$menu->session->sessName = '';
$out = postPin(['bootpin' => '424242', 'sessionPinConfirm' => 1], $menu, '10.0.0.7');
$t->check(
    'a canceled session (blank name) is refused',
    false !== strpos($out, 'That session can no longer be joined.') && 0 === count($menu->joins)
);
$refused = auditRows('bootpin.rejected');
$t->check(
    'each refusal after a match names its reason and says it was not counted',
    5 === count($refused)
    && 3 === count(array_filter($refused, function ($r) {
        return rowHas($r, 'requester lost permission to start multicast tasks');
    }))
    && 2 === count(array_filter($refused, function ($r) {
        return rowHas($r, 'session not joinable');
    }))
    && 5 === count(array_filter($refused, function ($r) {
        return rowHas($r, 'matched but refused')
            && rowHas($r, 'not counted as a wrong PIN');
    }))
);
$t->check(
    'the refusal row does not carry the PIN',
    0 === count(array_filter($refused, function ($r) {
        return rowHas($r, '424242');
    }))
);
$t->check(
    'the refusals are audited as rejected and are not counted as wrong PINs',
    5 === count(auditRows('bootpin.rejected'))
    && $before === ($world->fails['ip:10.0.0.7']['count'] ?? 0)
);

// ---------------------------------------------------------------------------
// The image scope (#2213): Deploy Image by PIN.
// ---------------------------------------------------------------------------
$deployHost = new MenuPinDeployHost();
FogTestHarness::setStatic('FOGBase', 'Host', $deployHost);
$hooks = new MenuPinHooks();
FogTestHarness::setStatic('FOGBase', 'HookManager', $hooks);
setPerms(['task.task', 'tasktype.1']);
$postMac = 'AA:BB:CC:DD:EE:11';
$world->setField('audit', []);
livePin('515151', 'image', 21);

/**
 * Runs one image PIN post.
 *
 * @param array  $extra the posted fields beyond the PIN
 * @param object $menu  the menu under test
 * @param string $ip    the client address
 *
 * @return string
 */
function postImagePin(array $extra, $menu, $ip)
{
    return postPin(['bootpin' => '515151'] + $extra, $menu, $ip);
}

// Wrong in the image scope, and the two scopes do not open each other.
$out = postPin(['bootpin' => '111111', 'imagePinDeploy' => 1], newMenu(), '10.0.1.1');
$t->check('a wrong image PIN says so', false !== strpos($out, 'echo That PIN is not valid.'));
$t->check('and clears the PIN variable', false !== strpos($out, 'clear bootpin'));
$rej = auditRows('bootpin.rejected');
$t->check(
    'and audits a denied rejection whose subject is an image',
    1 === count($rej) && in_array('denied', $rej[0], true) && in_array('image', $rej[0], true)
);
$out = postPin(['bootpin' => '424242', 'imagePinDeploy' => 1], newMenu(), '10.0.1.2');
$t->check(
    'a SESSION PIN typed at Deploy Image by PIN is wrong',
    false !== strpos($out, 'echo That PIN is not valid.') && false === strpos($out, 'menu Deploy')
);
$menu = newMenu();
$out = postImagePin(['sessionPinJoin' => 1], $menu, '10.0.1.3');
$t->check(
    'an IMAGE PIN typed at Join Multicast Session by PIN is wrong, and joins nothing',
    false !== strpos($out, 'echo That PIN is not valid.') && 0 === count($menu->joins)
);

// A right PIN: the confirm menu, and no task yet.
$world->setField('audit', []);
$menu = newMenu();
$out = postImagePin(['imagePinDeploy' => 1], $menu, '10.0.1.7');
$lines = explode("\n", rtrim($out));
$t->check('a right image PIN gets the image confirm menu', in_array('menu Deploy this image?', $lines, true));
$t->check('and no task is made yet', 0 === count($deployHost->calls) && 0 === count($menu->falseCalls));
$t->check('and nothing is audited as used yet', 0 === count(auditRows('bootpin.used')));
$t->check('the confirm names the image, as a menu gap', in_array('item --gap Image: win11 base (v2)', $lines, true));
$t->check('and its OS', in_array('item --gap OS: Windows 11', $lines, true));
$t->check('and Reboot after the deploy', in_array('item --gap After the deploy: Reboot', $lines, true));
$menuAt = array_search('menu Deploy this image?', $lines, true);
$firstChoice = array_search('item --key d pindeploy Deploy', $lines, true);
$gapAts = array_keys(preg_grep('/^item --gap/', $lines));
$t->check(
    'every fact is INSIDE the menu: after `menu`, before the first choosable item',
    false !== $menuAt && false !== $firstChoice && 4 === count($gapAts)
    && min($gapAts) > $menuAt && max($gapAts) < $firstChoice
);
$t->check(
    'and none is an echo, which `menu` would clear off the screen',
    0 === count(preg_grep('/^echo (Image|OS|After the deploy)/', $lines))
);
$t->check('Back is the second item', in_array('item --key b pinback Back', $lines, true));
$t->check('Deploy is the default choice', in_array('choose --default pindeploy pinchoice || goto pinback', $lines, true));
$deployAt = array_search(':pindeploy', $lines, true);
$backAt = array_search(':pinback', $lines, true);
$bootAt = array_search(':bootme', $lines, true);
$t->check(
    'the script has :pindeploy, :pinback and :bootme in that order',
    false !== $deployAt && $deployAt < $backAt && $backAt < $bootAt
);
$deployBlock = array_slice($lines, (int)$deployAt, (int)$backAt - (int)$deployAt);
$backBlock = array_slice($lines, (int)$backAt, (int)$bootAt - (int)$backAt);
$t->check(
    'Deploy re-posts the PIN with the image confirm flag',
    in_array('param bootpin ${bootpin}', $deployBlock, true)
    && in_array('param imagePinConfirm 1', $deployBlock, true)
);
$t->check('Deploy goes to :bootme', in_array('goto bootme', $deployBlock, true));
$t->check('the script posts no username or password', 0 === count(preg_grep('/username|password/', $lines)));
$t->check('Back clears the PIN', in_array('clear bootpin', $backBlock, true));
$t->check(
    'Back posts no PIN and no confirm flag',
    0 === count(preg_grep('/bootpin|imagePinConfirm/', array_diff($backBlock, ['clear bootpin', ':pinback'])))
);
$t->check(
    'both blocks post the MAC and the arch',
    in_array('param mac0 ${net0/mac}', $deployBlock, true)
    && in_array('param mac0 ${net0/mac}', $backBlock, true)
    && in_array('param arch ${arch}', $deployBlock, true)
    && in_array('param arch ${arch}', $backBlock, true)
);
$t->check(
    'the script ends with the chain to boot.php',
    'chain -ar http://fog.test/fog/ipxe/boot.php##params' === end($lines)
);
$t->check('the PIN is not printed', false === strpos($out, '515151'));

$menu = newMenu();
$out = postImagePin(['imagePinDeploy' => 1, 'extraargs' => 'shutdown=1'], $menu, '10.0.1.7');
$t->check('a shutdown request says Shutdown', false !== strpos($out, 'item --gap After the deploy: Shutdown'));

// The names are typed by whoever made the image and the OS.
$menu = newMenu();
$menu->image->imgName = "evil\necho pwned && chain http://x/a || \${username}";
$menu->image->osName = "bad\nreboot && \${password}";
$out = postImagePin(['imagePinDeploy' => 1], $menu, '10.0.1.7');
$nameLines = preg_grep('/^item --gap (Image|OS):/', explode("\n", $out));
$t->check(
    'an image or OS name cannot add a line, a command separator or a variable',
    2 === count($nameLines)
    && 2 === count(preg_grep('/^item --gap (Image|OS): [A-Za-z0-9 ._()+,@-]*$/', $nameLines))
    && 0 === count(preg_grep('/^(echo pwned|reboot)/', explode("\n", $out)))
    && false === strpos($out, 'chain http://x/a')
    && false === strpos($out, '${username}')
    && false === strpos($out, '${password}')
);

// Confirm: the task carries the PIN's image, owned by the requester, and the
// host's own image is untouched.
$world->setField('audit', []);
$menu = newMenu();
$out = postImagePin(['imagePinConfirm' => 1], $menu, '10.0.1.7');
$t->check('the confirm post makes one task', 1 === count($deployHost->calls));
$args = $deployHost->calls[0] ?? [];
$t->check('a Deploy task type', ($args[0] ?? null) instanceof MenuPinTaskType && 1 === $args[0]->id);
$t->check('named as Deploy Image names it', 'AutoRegTask' === ($args[1] ?? ''));
$t->check('owned by the requester, not by a typed username', 'tech.admin' === ($args[6] ?? ''));
$t->check('not a shutdown', false === ($args[2] ?? null));
$t->check('and not a debug task', false === ($args[3] ?? null));
$t->check('the host method is told the image as its taskImageID argument', 19 === count($args) && 21 === $args[17]);
$t->check('and the disk-select slot is 0 with FOG_DISKSELECT_CONSOLE unset (#2640)', 0 === $args[18]);
$t->check('and the Group-style imageID argument stays 0', 0 === $args[16]);
$t->check('the host is not written to at all', 0 === count($deployHost->writes));
$t->check('the host still holds its own image', 77 === $deployHost->get('imageID'));
$t->check('the PIN variable is cleared before the task', false !== strpos($out, 'clear bootpin'));
$t->check('and the script chains on, not to a menu', false !== strpos($out, 'chain -ar http://fog.test/fog/ipxe/boot.php'));
$used = auditRows('bootpin.used');
$t->check('one bootpin.used audit row', 1 === count($used));
$t->check(
    'created by the requester, from the boot-pin source, for the image, naming the MAC',
    1 === count($used) && in_array('tech.admin', $used[0], true)
    && in_array('boot-pin', $used[0], true)
    && in_array('image', $used[0], true)
    && rowHas($used[0], 'aa:bb:cc:dd:ee:11')
    && !rowHas($used[0], '515151')
);
// One PIN serves any number of hosts.
$out = postImagePin(['imagePinConfirm' => 1], newMenu(), '10.0.1.8');
$t->check('the same PIN deploys a second host', 2 === count($deployHost->calls) && 21 === $deployHost->calls[1][17]);
// Shutdown and debug come from the same extra arguments Deploy Image reads.
$deployHost->forget();
postImagePin(['imagePinConfirm' => 1, 'extraargs' => 'shutdown=1 mode=debug'], newMenu(), '10.0.1.8');
$t->check(
    'a shutdown and a debug request reach the task',
    1 === count($deployHost->calls) && true === $deployHost->calls[0][2] && true === $deployHost->calls[0][3]
);
// A task error can name the image, which the PIN chose: it must not reach
// the script as a command, a setting or a second line.
$deployHost->forget();
$deployHost->throws = "Image bad\necho pwned \${x} && boot";
$out = postImagePin(['imagePinConfirm' => 1], newMenu(), '10.0.1.8');
$deployHost->throws = '';
$t->check(
    'a task error reaches the script sanitized: one echo line, no newline, ${} or &&',
    false !== strpos($out, "\necho Image badecho pwned x  boot\n")
    && false === strpos($out, "bad\necho pwned")
    && false === strpos($out, '${x}')
    && false === strpos($out, '&& boot')
);
$deployHost->forget();
$deployHost->throws = "SQLSTATE[42S22]: Unknown column 'fixture'";
$out = postImagePin(['imagePinConfirm' => 1], newMenu(), '10.0.1.8');
$deployHost->throws = '';
$t->check(
    'a database error does not reach the screen',
    false === strpos($out, 'SQLSTATE') && false !== strpos($out, "\necho The server could not create the task.")
);
// ...and the technician still reads the whole message: a real refusal is
// longer than a name and carries colons and translated letters.
$deployHost->forget();
$long = 'L’image n’est pas activée: image is x86_64, host is arm64 -> Site2 storage group';
$deployHost->throws = $long;
$out = postImagePin(['imagePinConfirm' => 1], newMenu(), '10.0.1.8');
$deployHost->throws = '';
$t->check(
    'a task error keeps its full text: colons, accents and the part past 64 characters',
    false !== strpos($out, "\necho " . $long . "\n")
);
// A trailing backslash would continue the echo onto the next script line.
$deployHost->forget();
$deployHost->throws = 'Path is C:\\';
$out = postImagePin(['imagePinConfirm' => 1], newMenu(), '10.0.1.8');
$deployHost->throws = '';
$t->check(
    'a task error ending in a backslash does not continue onto the next line',
    false !== strpos($out, "\necho Path is C:\n")
);
$deployHost->forget();

// A host that is not registered, or is pending, is imaged by falseTasking(),
// as the owner and with the PIN's image.
$deployHost->forget();
foreach (['unregistered', 'pending'] as $state) {
    $deployHost->valid = 'unregistered' !== $state;
    $deployHost->pending = 'pending' === $state;
    $menu = newMenu();
    ob_start();
    $menu->deployImagePin($menu->image, 'tech.admin');
    ob_end_clean();
    $t->check(
        "an $state host goes through falseTasking() with the PIN's image and the owner",
        1 === count($menu->falseCalls)
        && '' === $menu->falseCalls[0][0]
        && $menu->image === $menu->falseCalls[0][1]
        && 'tech.admin' === $menu->falseCalls[0][2]
        && 0 === count($deployHost->calls)
    );
}
$deployHost->valid = true;
$deployHost->pending = false;

// A WIM image (#3576), and one edition of a WIM file (#3571): image 21 uses
// the file of image 22. The PIN hands on the image that its maker picked.
// createImagePackage() and falseTasking() find the image with the file. The
// PIN post of a computer with no host record needs the menu rows, so
// tests/hostless-wim-deploy-db.test.php has that one.
$wimHandedOn = static function (string $what) use ($t, $deployHost): void {
    $deployHost->forget();
    $menu = newMenu();
    $menu->image->engine = 'wim';
    postImagePin(['imagePinConfirm' => 1], $menu, '10.0.1.8');
    $t->check(
        "$what: one task of the image of the PIN",
        [] === $menu->falseCalls && 1 === count($deployHost->calls) && 21 === $deployHost->calls[0][17]
    );
};
$wimHandedOn('a WIM image');
$plainPdo = $db->pdo;
$db->pdo = new class extends FogFakePdo {
    public function prepare($sql)
    {
        return false !== strpos($sql, '`imageWimSourceID` IS NOT NULL')
            ? new FogFakeStatement([[0 => 21, 1 => 22]], $this->bindLog, $sql)
            : parent::prepare($sql);
    }
};
$wimHandedOn('an edition whose owner the requester may see');
// A site hides the owner: the maker may not give the edition.
$world->setField('audit', []);
$hooks->hidden = [22];
foreach (['imagePinDeploy', 'imagePinConfirm'] as $flag) {
    $deployHost->forget();
    $menu = newMenu();
    $out = postImagePin([$flag => 1], $menu, '10.0.1.8');
    $t->check(
        "an edition that its maker may not give: refused on the $flag post, with no task",
        false !== strpos($out, 'That image is no longer available.')
        && 0 === count($deployHost->calls) && 0 === count($menu->falseCalls)
    );
}
$t->check('and each refusal has its audit row', 2 === count(array_filter(auditRows('bootpin.rejected'), function ($r) {
    return rowHas($r, 'image outside the requester site scope');
})));
$hooks->hidden = [];
$db->pdo = $plainPdo;

// Use-time refusals after the hash matched: plain, and not counted. Each is
// tried on the PIN post and on the confirm post.
$world->setField('audit', []);
$deployHost->forget();
$beforeFails = $world->fails['ip:10.0.1.9']['count'] ?? 0;
$refusals = [
    [
        'requester lost task.task',
        'requester lost permission to start deploy tasks',
        'may no longer start deploy tasks',
        function ($m) {
            setPerms(['tasktype.1']);
        }
    ],
    [
        'requester lost the Deploy task type',
        'requester lost permission to start deploy tasks',
        'may no longer start deploy tasks',
        function ($m) {
            setPerms(['task.task', 'tasktype.8']);
        }
    ],
    [
        'requester was deleted',
        'requester lost permission to start deploy tasks',
        'may no longer start deploy tasks',
        function ($m) {
            $m->requester->valid = false;
        }
    ],
    [
        'requester is API only',
        'requester lost permission to start deploy tasks',
        'may no longer start deploy tasks',
        function ($m) {
            $m->requester->apiOnly = true;
        }
    ],
    [
        'image was deleted',
        'image no longer exists',
        'That image is no longer available.',
        function ($m) {
            $m->image->exists = false;
        }
    ],
    [
        'image was disabled',
        'image not enabled',
        'That image is no longer available.',
        function ($m) {
            $m->image->enabled = 0;
        }
    ],
    [
        'image is outside the requester site scope',
        'image outside the requester site scope',
        'That image is no longer available.',
        function ($m) use ($hooks) {
            $hooks->hidden = [21];
        }
    ],
];
foreach ($refusals as $r) {
    foreach (['imagePinDeploy', 'imagePinConfirm'] as $flag) {
        $menu = newMenu();
        $r[3]($menu);
        // Each post is judged on its own: a task a mutant made on an earlier
        // one must not fail the checks that follow it.
        $deployHost->forget();
        $out = postImagePin([$flag => 1], $menu, '10.0.1.9');
        $t->check(
            "{$r[0]}: refused on the $flag post, with no task and no menu",
            false !== strpos($out, $r[2])
            && 0 === count($deployHost->calls)
            && false === strpos($out, 'menu Deploy')
            && false === strpos($out, 'param imagePinConfirm')
        );
        setPerms(['task.task', 'tasktype.1']);
        $hooks->hidden = [];
    }
}
$refused = auditRows('bootpin.rejected');
$t->check(
    'each of the 14 refusals names its reason, says it was not counted, and is for an image',
    14 === count($refused)
    && 8 === count(array_filter($refused, function ($r) {
        return rowHas($r, 'requester lost permission to start deploy tasks');
    }))
    && 2 === count(array_filter($refused, function ($r) {
        return rowHas($r, 'image no longer exists');
    }))
    && 2 === count(array_filter($refused, function ($r) {
        return rowHas($r, 'image not enabled');
    }))
    && 2 === count(array_filter($refused, function ($r) {
        return rowHas($r, 'image outside the requester site scope');
    }))
    && 14 === count(array_filter($refused, function ($r) {
        return rowHas($r, 'matched but refused')
            && rowHas($r, 'not counted as a wrong PIN')
            && in_array('image', $r, true)
            && in_array('boot-pin', $r, true)
            && !rowHas($r, '515151');
    }))
);
$t->check(
    'and none of them was counted as a wrong PIN',
    $beforeFails === ($world->fails['ip:10.0.1.9']['count'] ?? 0)
);

// ---------------------------------------------------------------------------
// Unattended image PINs (#2639): the stored flag skips the confirm menu.
// ---------------------------------------------------------------------------
livePin('626262', 'image', 21, 1);

// The first post of an unattended PIN makes the task at once.
$world->setField('audit', []);
$deployHost->forget();
$menu = newMenu();
$out = postPin(['bootpin' => '626262', 'imagePinDeploy' => 1], $menu, '10.0.2.1');
$t->check(
    'an unattended PIN makes the task on the first post, with no confirm menu',
    1 === count($deployHost->calls)
    && 21 === ($deployHost->calls[0][17] ?? null)
    && 'tech.admin' === ($deployHost->calls[0][6] ?? null)
    && false === strpos($out, 'bootpinimageconfirm')
    && false === strpos($out, 'menu Deploy this image?')
    && false === strpos($out, 'param imagePinConfirm')
);
$t->check(
    'and clears the PIN and chains on, as the confirm post does',
    false !== strpos($out, 'clear bootpin')
    && false !== strpos($out, 'chain -ar http://fog.test/fog/ipxe/boot.php')
);
$used = auditRows('bootpin.used');
$t->check(
    'and audits one bootpin.used row that says unattended=1',
    1 === count($used) && rowHas($used[0], 'unattended=1')
    && in_array('tech.admin', $used[0], true)
    && !rowHas($used[0], '626262')
);

// An interactive PIN is unchanged: the menu, no task, and a confirm post
// that is audited without the unattended mark.
$world->setField('audit', []);
$deployHost->forget();
$out = postImagePin(['imagePinDeploy' => 1], newMenu(), '10.0.2.2');
$t->check(
    'an interactive PIN still gets the bootpinimageconfirm menu and no task',
    false !== strpos($out, 'menu Deploy this image?')
    && 0 === count($deployHost->calls)
);
postImagePin(['imagePinConfirm' => 1], newMenu(), '10.0.2.2');
$used = auditRows('bootpin.used');
$t->check(
    'and its confirm post deploys, audited without unattended=1',
    1 === count($deployHost->calls)
    && 1 === count($used) && !rowHas($used[0], 'unattended')
);

// No request parameter turns it on: only the stored row does.
$deployHost->forget();
$out = postImagePin(
    ['imagePinDeploy' => 1, 'unattended' => 1, 'bpUnattended' => 1],
    newMenu(),
    '10.0.2.3'
);
$t->check(
    'a posted unattended or bpUnattended does not skip the menu of an interactive PIN',
    false !== strpos($out, 'menu Deploy this image?')
    && 0 === count($deployHost->calls)
);

// Every check before the menu still runs for an unattended PIN. Moving the
// unattended branch above them makes these deploy, and fail.
$world->setField('audit', []);
foreach ($refusals as $r) {
    $menu = newMenu();
    $r[3]($menu);
    $deployHost->forget();
    $out = postPin(['bootpin' => '626262', 'imagePinDeploy' => 1], $menu, '10.0.2.4');
    $t->check(
        "unattended, {$r[0]}: refused exactly as an interactive PIN is, with no task",
        false !== strpos($out, $r[2])
        && 0 === count($deployHost->calls)
        && false === strpos($out, 'menu Deploy')
    );
    setPerms(['task.task', 'tasktype.1']);
    $hooks->hidden = [];
}
$t->check(
    'and each of those refusals is audited as matched but refused',
    count($refusals) === count(array_filter(auditRows('bootpin.rejected'), function ($r) {
        return rowHas($r, 'matched but refused');
    }))
);
$t->check('and none of them wrote a bootpin.used row', 0 === count(auditRows('bootpin.used')));

// A locked-out client is refused before the PIN is looked at, unattended or
// not: 10.0.0.1 was locked by the six wrong PINs above.
$deployHost->forget();
$out = postPin(['bootpin' => '626262', 'imagePinDeploy' => 1], newMenu(), '10.0.0.1');
$t->check(
    'an unattended PIN from a locked-out client is refused, with no task',
    false !== strpos($out, 'Too many wrong PINs') && 0 === count($deployHost->calls)
);
// A wrong PIN is wrong whatever any live PIN's mode is.
$out = postPin(['bootpin' => '626263', 'imagePinDeploy' => 1], newMenu(), '10.0.2.5');
$t->check(
    'a wrong PIN beside a live unattended one is refused, with no task',
    false !== strpos($out, 'echo That PIN is not valid.') && 0 === count($deployHost->calls)
);

// ---------------------------------------------------------------------------
// FOG_DISKSELECT_CONSOLE (#2640): an interactive PIN may ask for the target
// disk; an unattended one never does.
// ---------------------------------------------------------------------------
FogTestHarness::setStatic(
    'FOGBase',
    '_settingsCache',
    ['FOG_DISKSELECT_CONSOLE' => ['value' => '1', 'ts' => time()]]
);
livePin('737373', 'image', 21, 0);
livePin('747474', 'image', 21, 1);

// A registered host: slot 19 of createImagePackage() is 2 for an interactive
// PIN and 0 for an unattended one.
$deployHost->forget();
postPin(['bootpin' => '737373', 'imagePinConfirm' => 1, 'imagePinDeploy' => 1], newMenu(), '10.0.3.1');
$t->check(
    'setting on: an interactive PIN asks for the disk (slot 19 is 2)',
    1 === count($deployHost->calls) && 2 === ($deployHost->calls[0][18] ?? null)
);
$deployHost->forget();
postPin(['bootpin' => '747474', 'imagePinDeploy' => 1], newMenu(), '10.0.3.2');
$t->check(
    'setting on: an unattended PIN never asks for the disk (slot 19 is 0)',
    1 === count($deployHost->calls) && 0 === ($deployHost->calls[0][18] ?? null)
);

// A host that is not registered: deployImagePin() hands its askDisk value to
// falseTasking(). Called directly, as above: bootPin() for an unregistered
// host first reads the menu rows in _refuseUnregistered(), which this fake
// has none of.
$deployHost->valid = false;
foreach ([true, false] as $askDisk) {
    $menu = newMenu();
    ob_start();
    $menu->deployImagePin($menu->image, 'tech.admin', $askDisk);
    ob_end_clean();
    $t->check(
        'hostless: deployImagePin() passes askDisk ' . var_export($askDisk, true) . ' to falseTasking()',
        1 === count($menu->falseCalls) && $askDisk === $menu->falseCalls[0][3]
    );
}
$menu = newMenu();
ob_start();
$menu->deployImagePin($menu->image, 'tech.admin');
ob_end_clean();
$t->check(
    'hostless: deployImagePin() asks for the disk by default',
    1 === count($menu->falseCalls) && true === $menu->falseCalls[0][3]
);
$deployHost->valid = true;

// ---------------------------------------------------------------------------
// The host's site scope (#2641): the PIN carries the requester's rights, so a
// registered host outside the requester's sites is refused, as at the console.
// ---------------------------------------------------------------------------
$msg = 'echo This host is not in a site this account manages.';
$deployHost->forget();
$deployHost->valid = true;
$deployHost->pending = false;
$hooks->hiddenHosts = [31];
$hooks->forgetAsked();
$world->setField('audit', []);
livePin('818181', 'image', 21, 0);
livePin('828282', 'image', 21, 1);
livePin('838383', 'session', 12, 0);
setPerms(['task.task', 'tasktype.1', 'tasktype.8']);

// Image PIN, confirm post: refused, no task, and the PIN is not used.
$menu = newMenu();
$out = postPin(['bootpin' => '818181', 'imagePinConfirm' => 1, 'imagePinDeploy' => 1], $menu, '10.0.4.1');
$t->check('image PIN, host out of scope: refused with the console message', false !== strpos($out, $msg));
$t->check('and the PIN variable is cleared', false !== strpos($out, 'clear bootpin'));
$t->check(
    'and no task is made',
    0 === count($deployHost->calls) && 0 === count($menu->falseCalls)
);
$t->check('and the PIN is not audited as used', 0 === count(auditRows('bootpin.used')));
$t->check(
    'and the scope was asked for the host with the requester id (5)',
    $hooks->askedIs([[31, 5]])
);
// An unattended PIN, which would skip the confirm menu, is refused too.
$deployHost->forget();
$menu = newMenu();
$out = postPin(['bootpin' => '828282', 'imagePinDeploy' => 1], $menu, '10.0.4.2');
$t->check(
    'unattended image PIN, host out of scope: refused, no task',
    false !== strpos($out, $msg) && 0 === count($deployHost->calls)
);
// The refusal comes before the confirm menu.
$menu = newMenu();
$out = postPin(['bootpin' => '818181', 'imagePinDeploy' => 1], $menu, '10.0.4.3');
$t->check('the confirm menu is not shown either', false === strpos($out, 'menu Deploy this image?'));

// In scope: deploys as before.
$hooks->hiddenHosts = [];
$hooks->forgetAsked();
$deployHost->forget();
$out = postPin(['bootpin' => '818181', 'imagePinConfirm' => 1, 'imagePinDeploy' => 1], newMenu(), '10.0.4.4');
$t->check(
    'image PIN, host in scope: deploys',
    1 === count($deployHost->calls) && false === strpos($out, $msg)
);
$t->check('and the scope was asked with the requester id (5)', $hooks->askedIs([[31, 5]]));

// Session PIN: refused, no join.
$hooks->hiddenHosts = [31];
$menu = newMenu();
$out = postPin(['bootpin' => '838383', 'sessionPinConfirm' => 1], $menu, '10.0.4.5');
$t->check(
    'session PIN, host out of scope: refused, no join',
    false !== strpos($out, $msg) && 0 === count($menu->joins)
);
$menu = newMenu();
$out = postPin(['bootpin' => '838383', 'sessionPinJoin' => 1], $menu, '10.0.4.6');
$t->check('and no confirm menu', false === strpos($out, 'menu Join this multicast session?'));
$hooks->hiddenHosts = [];
$menu = newMenu();
$out = postPin(['bootpin' => '838383', 'sessionPinConfirm' => 1], $menu, '10.0.4.7');
$t->check('session PIN, host in scope: joins', 1 === count($menu->joins));

// An unregistered host is not refused for site: no host to scope.
$hooks->hiddenHosts = [31];
$hooks->forgetAsked();
// bootPin() reads menu rows for an unregistered host, which this fake has
// none of, so the host check is called as the PIN paths call it.
$hostCheck = new \ReflectionMethod(IpxeBootMenu::class, '_hostOutOfScope');
$hostCheck->setAccessible(true);
$deployHost->valid = false;
$t->check(
    'unregistered host: not refused for site, and scope not asked',
    false === $hostCheck->invoke(newMenu(), 5) && $hooks->askedIs([])
);
$deployHost->valid = true;
$deployHost->pending = true;
$t->check(
    'pending host: not refused for site, and scope not asked',
    false === $hostCheck->invoke(newMenu(), 5) && $hooks->askedIs([])
);
$deployHost->pending = false;
$t->check(
    'registered host out of scope: refused',
    true === $hostCheck->invoke(newMenu(), 5)
);

/**
 * The archive rows visible to the authenticated image-PIN flow.
 */
class MenuPinArchivePdo extends FogFakePdo
{
    /** @var bool */
    public $archiveAvailable = true;
    /** @var bool */
    public $manifestAvailable = true;

    public function prepare($sql)
    {
        if (0 === strpos($sql, 'SELECT `iaGeneration`,')) {
            // Generation 0, no recorded settings, the engine of the image.
            return new FogFakeStatement([[0, null, 'partclone']]);
        }
        if (0 === strpos($sql, 'SELECT `iaID`, `iaGeneration`,')) {
            return new FogFakeStatement([[
                'iaID' => 6, 'iaGeneration' => 0, 'iaNodeID' => 2,
                'iaState' => 'archived', 'iaBytes' => 1024, 'iaCreated' => '2026-12-01',
                'iaProtected' => 0, 'iaLabel' => "Pinned\ngoto injected",
            ]]);
        }
        if (0 === strpos($sql, 'SELECT COUNT(*) AS `n`')) {
            return new class extends FogFakeStatement {
                public function __construct()
                {
                    parent::__construct([]);
                }

                public function fetch($mode = null): array
                {
                    return ['n' => 1, 'bytes' => 1024];
                }
            };
        }
        if (0 === strpos($sql, 'SELECT `iaNodeID` FROM `imageArchive`')) {
            return new FogFakeStatement($this->archiveAvailable ? [2] : []);
        }
        if (0 === strpos($sql, 'SELECT 1 FROM `imageManifestFiles`')) {
            return new FogFakeStatement($this->manifestAvailable ? [[1]] : []);
        }
        return parent::prepare($sql);
    }
}

$t->check(
    'the settings page draws the archive setting as a checkbox',
    false !== strpos(
        (string)file_get_contents(__DIR__ . '/../packages/web/src/Pages/FOGConfigurationPage.php'),
        "'FOG_PXE_ARCHIVE_DEPLOY' => true"
    )
);
$hooks->hiddenHosts = [];
$archivePdo = new MenuPinArchivePdo();
$db->pdo = $archivePdo;
$archivedPin = ['bootpin' => '818181', 'imagePinDeploy' => 1];
$archivedPost = $archivedPin + ['imagePinConfirm' => 1, 'archiveGeneration' => '0'];
FogTestHarness::setStatic(
    'FOGBase',
    '_settingsCache',
    ['FOG_PXE_ARCHIVE_DEPLOY' => ['value' => '0', 'ts' => time()]]
);
$deployHost->forget();
$out = postPin($archivedPost, newMenu(), '10.0.5.1');
$t->check(
    'the disabled setting refuses a direct submit instead of deploying Current',
    0 === count($deployHost->calls) && false !== strpos($out, 'deployment from PXE is disabled')
);

FogTestHarness::setStatic(
    'FOGBase',
    '_settingsCache',
    ['FOG_PXE_ARCHIVE_DEPLOY' => ['value' => '1', 'ts' => time()]]
);
$deployHost->forget();
$out = postPin($archivedPin, newMenu(), '10.0.5.2');
$t->check(
    'an authorized interactive PIN offers generation zero with Current selected',
    0 === count($deployHost->calls)
    && false !== strpos($out, 'choose --default current archiveGeneration')
    && false !== strpos($out, 'item 0 Generation 0 - 2026-12-01 - 1,024 bytes')
    && false !== strpos($out, 'settings not recorded')
    && false === strpos($out, "\ngoto injected")
);
$out = postPin($archivedPin + ['extraargs' => 'shutdown=1'], newMenu(), '10.0.5.10');
$t->check(
    'the generation menu passes the shutdown of the menu item on',
    false !== strpos($out, 'param extraargs "shutdown=1"') && false !== strpos($out, 'After the deploy: Shutdown')
);
$moved = newMenu();
$location = new \ReflectionProperty(IpxeBootMenu::class, '_hookMovedWeb');
$location->setAccessible(true);
$location->setValue($moved, true);
$out = postPin($archivedPin, $moved, '10.0.5.9');
$t->check(
    'the archive PIN form posts the generation and PIN to the main server despite a location hook',
    false !== strpos($out, 'param bootpin ${bootpin}')
    && false !== strpos($out, 'param archiveGeneration ${archiveGeneration}')
    && false !== strpos($out, ":bootlogin\n" . 'chain -ar ${boot-url}/service/ipxe/boot.php##params')
    && false === strpos($out, 'chain -ar http://fog.test/fog/ipxe/boot.php##params')
);
$out = postPin($archivedPost, newMenu(), '10.0.5.3');
$t->check(
    'an authenticated selection queues the exact generation and the PIN image',
    1 === count($deployHost->calls) && 0 === ($deployHost->calls[0][20] ?? null)
    && 21 === ($deployHost->calls[0][17] ?? null)
    && [] === $deployHost->writes
);

foreach (['', '-1', '00', '1e3', '9999999999999999999999999999', ['0']] as $invalid) {
    $deployHost->forget();
    $out = postPin(
        array_replace($archivedPost, ['archiveGeneration' => $invalid]),
        newMenu(),
        '10.0.5.4'
    );
    $t->check(
        'a malformed choice refuses the deploy',
        0 === count($deployHost->calls) && false !== strpos($out, 'selected archive generation is unavailable')
    );
}

$deployHost->forget();
$out = postPin(array_replace($archivedPost, ['bootpin' => '747474']), newMenu(), '10.0.5.5');
$t->check(
    'an unattended PIN cannot submit an archived generation',
    0 === count($deployHost->calls) && false !== strpos($out, 'unattended PIN deploys the current image')
);

$archivePdo->archiveAvailable = false;
$deployHost->forget();
$out = postPin($archivedPost, newMenu(), '10.0.5.6');
$t->check(
    'an archive that is no longer available refuses the deploy',
    0 === count($deployHost->calls) && false !== strpos($out, 'selected archive generation is unavailable')
);

$archivePdo->archiveAvailable = true;
$archivePdo->manifestAvailable = false;
$deployHost->forget();
$out = postPin($archivedPost, newMenu(), '10.0.5.7');
$t->check(
    'a missing capture manifest refuses the deploy',
    0 === count($deployHost->calls) && false !== strpos($out, 'selected archive generation is unavailable')
);

$deployHost->forget();
$out = postPin(array_replace($archivedPost, ['archiveGeneration' => 'current']), newMenu(), '10.0.5.8');
$t->check(
    'explicit Current survives a missing archive manifest',
    1 === count($deployHost->calls) && null === ($deployHost->calls[0][20] ?? null)
    && 21 === ($deployHost->calls[0][17] ?? null)
);

$hooks->hidden = [21];
$deployHost->forget();
$_POST = ['archiveGeneration' => '0'];
$_GET = [];
$select = new \ReflectionMethod(IpxeBootMenu::class, '_selectPxeDeploy');
$select->setAccessible(true);
ob_start();
$select->invoke(newMenu(), 21, 5);
$out = (string)ob_get_clean();
$t->check(
    'the logged-in Deploy Image entry rechecks image scope on archive submission',
    0 === count($deployHost->calls) && false !== strpos($out, 'not in a site this account manages')
);

// ---------------------------------------------------------------------------
// How a used PIN ended, in its history row. "used to deploy by host" only when
// the task exists.
// ---------------------------------------------------------------------------
$db->pdo = $plainPdo;
$hooks->hidden = [];
$hooks->hiddenHosts = [];
$deployHost->forget();
$deployHost->valid = true;
$deployHost->pending = false;
setPerms(['task.task', 'tasktype.1', 'tasktype.8']);
livePin('919191', 'image', 21, 0);
livePin('929292', 'image', 21, 1);
livePin('939393', 'session', 12, 0);

/**
 * Posts one PIN and returns the text and outcome of its bootpin.used row.
 *
 * @param array       $post the posted fields
 * @param MenuPinMenu $menu the menu under test
 *
 * @return array [rows written, text, outcome]
 */
function pinEnd(array $post, $menu)
{
    global $world;
    static $ip = 0;
    $world->setField('audit', []);
    $level = ob_get_level();
    try {
        postPin($post, $menu, '10.0.6.' . ++$ip);
    } catch (\Error $e) {
        // A throw goes on out of bootPin(), with its buffer still open.
        while (ob_get_level() > $level) {
            ob_end_clean();
        }
    }
    $rows = auditRows('bootpin.used');
    return [
        count($rows),
        (string)($rows[0][':alText_insert'] ?? ''),
        (string)($rows[0][':alOutcome_insert'] ?? '')
    ];
}

$mac = 'mac=aa:bb:cc:dd:ee:11';
$fault = "SQLSTATE[42S22]: Unknown column 'fixture'";
$pins = [
    'attended' => [['bootpin' => '919191', 'imagePinConfirm' => 1], ''],
    'unattended' => [['bootpin' => '929292', 'imagePinDeploy' => 1], ' unattended=1']
];
foreach ($pins as $kind => list($post, $suffix)) {
    $ok = [1, "pin=9 used to deploy by host $mac$suffix", 'allowed'];
    $failed = [1, "pin=9 matched but the deploy failed; $mac$suffix", 'failed'];
    $denied = static function (string $why) use ($mac, $suffix): array {
        return [1, "pin=9 matched but the deploy was refused: $why; $mac$suffix", 'denied'];
    };

    $t->check("$kind: a task made reads as a deploy", $ok === pinEnd($post, newMenu()));

    $deployHost->error = new DeployRefused('Image is protected');
    $t->check(
        "$kind: a refusal by the deploy policy is denied, with its reason",
        $denied('Image is protected') === pinEnd($post, newMenu())
    );
    $deployHost->error = new \Exception($fault);
    $end = pinEnd($post, newMenu());
    $t->check(
        "$kind: a database error is failed, and its text is not in the row",
        $failed === $end && false === strpos($end[1], 'SQLSTATE')
    );
    $deployHost->error = new \Error('broken');
    $t->check("$kind: a throw that nothing catches is failed", $failed === pinEnd($post, newMenu()));
    $deployHost->error = null;

    $menu = newMenu();
    $menu->noType = true;
    $t->check("$kind: a missing task type is failed", $failed === pinEnd($post, $menu));

    // A computer with no task in its own record: falseTasking() ends the row.
    $hostless = static function (?\Closure $onFalse) use ($deployHost): MenuPinMenu {
        $deployHost->pending = false;
        $m = newMenu();
        $m->onParties = static function () use ($deployHost): void {
            $deployHost->pending = true;
        };
        $m->onFalse = $onFalse;
        return $m;
    };
    $t->check(
        "$kind pending: a task of falseTasking() reads as a deploy, not as a join",
        $ok === pinEnd($post, $hostless(static function (MenuPinMenu $m): void {
            $m->inner('_endPinRow', 'allowed', 'joined by host');
        }))
    );
    $t->check(
        "$kind pending: a refusal of falseTasking() is denied",
        $denied('No node') === pinEnd($post, $hostless(static function (MenuPinMenu $m): void {
            $m->inner('_endPinRow', 'denied', 'No node');
        }))
    );
    $t->check(
        "$kind pending: a throw of falseTasking() is failed",
        $failed === pinEnd($post, $hostless(static function () use ($fault): void {
            throw new \Exception($fault);
        }))
    );
    $t->check(
        "$kind pending: a return with no result written is failed",
        $failed === pinEnd($post, $hostless(null))
    );
    $menu = $hostless(null);
    $menu->realFalse = true;
    $deployHost->maintenance = true;
    $t->check(
        "$kind: a maintenance-only computer is denied",
        $denied('This host is reserved for firmware maintenance.') === pinEnd($post, $menu)
    );
    $deployHost->maintenance = false;
    $deployHost->pending = false;
}

// The archived generation, which only an attended PIN may pick.
$db->pdo = $archivePdo;
$archivePdo->manifestAvailable = true;
$post = ['bootpin' => '919191', 'imagePinConfirm' => 1, 'archiveGeneration' => '0'];
$t->check(
    'archived: a task made reads as a deploy',
    [1, "pin=9 used to deploy by host $mac", 'allowed'] === pinEnd($post, newMenu())
);
$deployHost->error = new DeployRefused('No archive here');
$t->check(
    'archived: a refusal is denied, with its reason',
    [1, "pin=9 matched but the deploy was refused: No archive here; $mac", 'denied']
    === pinEnd($post, newMenu())
);
$deployHost->error = new \Exception($fault);
$t->check(
    'archived: a database error is failed, and its text is not in the row',
    [1, "pin=9 matched but the deploy failed; $mac", 'failed'] === pinEnd($post, newMenu())
);
$deployHost->error = null;
$db->pdo = $plainPdo;

// A session PIN reads as it did.
$post = ['bootpin' => '939393', 'sessionPinConfirm' => 1];
$join = static function (string $outcome, string $detail): MenuPinMenu {
    $m = newMenu();
    $m->onJoin = static function (MenuPinMenu $m) use ($outcome, $detail): void {
        $m->inner('_endPinRow', $outcome, $detail);
    };
    return $m;
};
$t->check(
    'session: the request text is unchanged',
    [1, "pin=9 matched, join requested by host $mac", 'allowed'] === pinEnd($post, newMenu())
);
$t->check(
    'session: the joined text is unchanged',
    [1, "pin=9 joined by host $mac", 'allowed'] === pinEnd($post, $join('allowed', 'joined by host'))
);
$t->check(
    'session: the refused text is unchanged',
    [1, "pin=9 matched but the join was refused: Full; $mac", 'denied']
    === pinEnd($post, $join('denied', 'Full'))
);
$t->check(
    'session: the failed text is unchanged',
    [1, "pin=9 matched but the join failed; $mac", 'failed']
    === pinEnd($post, $join('failed', 'x'))
);

$t->finish();
