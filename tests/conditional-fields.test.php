<?php
/**
 * Conditional form fields (#3385): the declaration, the server rule, and the
 * first conversion.
 *
 *  - FOGPageRender::fieldWhen() writes the exact attributes, from a page and
 *    from code that is not a page;
 *  - a model's $databaseFieldsRequiredWhen makes save() throw, not return
 *    false, for an empty field while the controller matches, and never
 *    otherwise;
 *  - the Image add page, create modal and edit page declare the engine of
 *    each field, and no script holds the old field list.
 *
 * The browser half is tests/conditional-fields-js.test.sh.
 *
 * DB-free.
 *
 * Usage: php tests/conditional-fields.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require_once __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('conditional-fields');
FogTestHarness::fakeDb();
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
        $arguments['StorageNode'] = $node;
    }
);
FogTestHarness::setStatic('FOGBase', 'FOGCore', new \FOG\Base\FOGCore());
$t = new FogChecks();

// ----- fieldWhen()

/** A plugin hook: not a FOGPage, so it calls the helper as a static. */
class CfHook
{
    public static function markup($show, $require = [], $enable = [])
    {
        return \FOG\Base\FOGPage::fieldWhen($show, $require, $enable);
    }
}
foreach ([
    'one controller' => [
        [['engine' => ['wim']]],
        ' data-show-when=\'{"engine":["wim"]}\''
    ],
    'two controllers, and a single value for a list' => [
        [['mode' => ['a', 'b'], 'useTls' => 'checked']],
        ' data-show-when=\'{"mode":["a","b"],"useTls":["checked"]}\''
    ],
    'both rules, and a number becomes text' => [
        [['level' => [1, 2]], ['level' => [2]]],
        ' data-show-when=\'{"level":["1","2"]}\' data-require-when=\'{"level":["2"]}\''
    ],
    'only a require rule' => [
        [[], ['engine' => ['wim']]],
        ' data-require-when=\'{"engine":["wim"]}\''
    ],
    'no rule' => [[[], []], ''],
    'not and min keep their shape' => [
        [['pin' => ['not' => ['']], 'tme' => ['min' => 5]]],
        ' data-show-when=\'{"pin":{"not":[""]},"tme":{"min":5}}\''
    ],
    'a list of rule sets' => [
        [[['type' => 'cname'], ['type' => ['host'], 'v6' => ['']]]],
        ' data-show-when=\'[{"type":["cname"]},{"type":["host"],"v6":[""]}]\''
    ],
    'only an enable rule' => [
        [[], [], ['all' => 'unchecked']],
        ' data-enable-when=\'{"all":["unchecked"]}\''
    ],
] as $label => list($args, $expected)) {
    $got = CfHook::markup(...$args);
    $t->check("fieldWhen(), $label: got $got", $expected === $got);
}
// A value cannot leave the attribute, and the browser reads it back exactly.
$odd = ['it\'s "a" <b> & &amp; é'];
$doc = new \DOMDocument();
$doc->loadHTML('<input' . CfHook::markup(['c' => $odd]) . '>');
$input = $doc->getElementsByTagName('input')->item(0);
$t->check(
    'fieldWhen(): quotes, tags and entities survive the round trip',
    1 === $input->attributes->length
    && ['c' => $odd] === json_decode($input->getAttribute('data-show-when'), true)
);

// ----- $databaseFieldsRequiredWhen

class CfModel extends \FOG\Base\FOGController
{
    protected $databaseTable = 'cfModel';
    protected $databaseFields = [
        'id' => 'cfID',
        'name' => 'cfName',
        'mode' => 'cfMode',
        'secure' => 'cfSecure',
        'secret' => 'cfSecret',
        'port' => 'cfPort',
        'ownerID' => 'cfOwnerID',
        'clientId' => 'cfClientId',
        'tenantId' => 'cfTenantId',
        'token' => 'cfToken'
    ];
    protected $sealedFields = ['token'];
    // One by its own name, one by its column: isValid() accepts both.
    protected $databaseFieldsNotInt = ['clientId', 'cfTenantId'];
    protected $databaseFieldsRequiredWhen = [
        'secret' => ['mode' => ['simple', 'ntlm']],
        'port' => ['mode' => ['tls'], 'secure' => [1]],
        'ownerID' => ['mode' => ['owned']],
        'clientId' => ['mode' => ['oauth']],
        'tenantId' => ['mode' => ['tenant']],
        'token' => ['mode' => ['token']]
    ];
}
class CfNoRules extends CfModel
{
    protected $databaseFieldsRequiredWhen = [];
}
class CfShapes extends CfModel
{
    protected $databaseFieldsRequiredWhen = [
        'secret' => ['mode' => ['not' => ['', 'none']]],
        'port' => ['secure' => ['min' => 5]],
        'token' => [['mode' => ['cname']], ['mode' => ['host'], 'name' => ['']]]
    ];
}
/**
 * A CfModel as load() leaves it: a found row, nothing marked as set.
 *
 * @param array $row the stored values
 *
 * @return CfModel
 */
function cfLoaded(array $row)
{
    $model = new CfModel();
    $base = new \ReflectionClass(\FOG\Base\FOGController::class);
    foreach (['data' => $row, 'original' => $row, 'found' => true] as $name => $value) {
        $prop = $base->getProperty($name);
        $prop->setAccessible(true);
        $prop->setValue($model, $value);
    }
    return $model;
}
/**
 * What save() does.
 *
 * @param array  $set   the fields to set
 * @param string $class the model
 *
 * @return string 'saved', 'false', or the refusal: its code and text
 */
function cfSave(array $set, $class = 'CfModel')
{
    $model = new $class();
    foreach ($set as $key => $value) {
        $model->set($key, $value);
    }
    try {
        return false === $model->save() ? 'false' : 'saved';
    } catch (\Exception $e) {
        return $e->getCode() . ' ' . $e->getMessage();
    }
}
$refused = function ($field) {
    return '400 Required database field is empty: ' . $field;
};
foreach ([
    'the controller matches and the field was never set' => [['mode' => 'simple'], $refused('secret')],
    'the second listed value' => [['mode' => 'ntlm', 'secret' => ''], $refused('secret')],
    'blanks are empty' => [['mode' => 'simple', 'secret' => '  '], $refused('secret')],
    'null is empty' => [['mode' => 'simple', 'secret' => null], $refused('secret')],
    'the field has a value' => [['mode' => 'simple', 'secret' => 'x'], 'saved'],
    'zero is a value' => [['mode' => 'simple', 'secret' => '0'], 'saved'],
    'the controller does not match' => [['mode' => 'none', 'secret' => ''], 'saved'],
    'the controller was never set' => [['name' => 'x'], 'saved'],
    'a value that only looks like a listed one' => [['mode' => 'Simple'], 'saved'],
    'both controllers match' => [['mode' => 'tls', 'secure' => 1], $refused('port')],
    'one of two controllers matches' => [['mode' => 'tls', 'secure' => 0], 'saved'],
    'a foreign key of 0 is empty' => [['mode' => 'owned', 'ownerID' => 0], $refused('ownerID')],
    'a foreign key with an id' => [['mode' => 'owned', 'ownerID' => 3], 'saved'],
    'a string that ends in id' => [['mode' => 'oauth', 'clientId' => 'fog-web'], 'saved'],
    'the same, declared by its column' => [['mode' => 'tenant', 'tenantId' => 'contoso'], 'saved'],
    'an empty sealed field' => [['mode' => 'token', 'token' => ''], $refused('token')],
] as $label => list($set, $expected)) {
    $got = cfSave($set);
    $t->check("save(), $label: expected '$expected', got '$got'", $expected === $got);
}
foreach ([
    'not: a value outside the list' => [['mode' => 'x'], $refused('secret')],
    'not: a listed value' => [['mode' => 'none'], 'saved'],
    'not: the controller was never set' => [['name' => 'x'], 'saved'],
    'min: at the number' => [['secure' => 5], $refused('port')],
    'min: below the number' => [['secure' => 4], 'saved'],
    'min: not a number' => [['secure' => 'x'], 'saved'],
    'list of sets: the first matches' => [['mode' => 'cname', 'secret' => 'x'], $refused('token')],
    'list of sets: the second matches' => [['mode' => 'host', 'secret' => 'x'], $refused('token')],
    'list of sets: neither matches' => [['mode' => 'host', 'name' => 'n', 'secret' => 'x'], 'saved'],
] as $label => list($set, $expected)) {
    $got = cfSave($set, 'CfShapes');
    $t->check("save(), $label: expected '$expected', got '$got'", $expected === $got);
}
// A loaded row that already breaks a rule is refused only when the caller set
// the field or a controller.
$broken = ['id' => 7, 'name' => 'old', 'mode' => 'simple', 'secret' => ''];
foreach ([
    'an unrelated field set' => [['name' => 'new'], 'saved'],
    'nothing set' => [[], 'saved'],
    'the controller set' => [['mode' => 'simple'], $refused('secret')],
    'the field set' => [['secret' => ''], $refused('secret')],
    'the field set by its column, as an API edit does' => [['cfSecret' => ''], $refused('secret')],
    'the field filled' => [['secret' => 'x'], 'saved'],
] as $label => list($set, $expected)) {
    $model = cfLoaded($broken);
    foreach ($set as $key => $value) {
        $model->set($key, $value);
    }
    try {
        $got = false === $model->save() ? 'false' : 'saved';
    } catch (\InvalidArgumentException $e) {
        $got = $e->getCode() . ' ' . $e->getMessage();
    }
    $t->check("save() of a loaded row, $label: expected '$expected', got '$got'", $expected === $got);
}
$model = cfLoaded(['id' => 7, 'mode' => 'simple', 'secret' => 'x'])->set('secret', '');
try {
    $got = false === $model->save() ? 'false' : 'saved';
} catch (\InvalidArgumentException $e) {
    $got = $e->getMessage();
}
$t->check("save(), an edit that clears the field is refused: got '$got'", false !== strpos($got, 'secret'));
// An id that no load() found is checked like a new row.
$got = cfSave(['id' => 7, 'mode' => 'simple']);
$t->check("save(), an id with no snapshot: got '$got'", $refused('secret') === $got);

// A stored secret this server has no key for reads as '', but it is not empty.
$model = new CfModel();
$model->set('mode', 'token');
$data = new \ReflectionProperty(\FOG\Base\FOGController::class, 'data');
$data->setAccessible(true);
$data->setValue($model, ['token' => 'fogsec1:' . str_repeat('ab', 16) . '|' . str_repeat('cd', 32)]
    + $data->getValue($model));
$readable = $model->get('token');
$sealed = $model->isSealedUnreadable('token');
try {
    $got = false === $model->save() ? 'false' : 'saved';
} catch (\InvalidArgumentException $e) {
    $got = $e->getMessage();
}
$t->check(
    "save(), a sealed value this server cannot open is not empty: got '$got'",
    '' === $readable && $sealed && 'saved' === $got
);
$got = cfSave(['mode' => 'simple'], 'CfNoRules');
$t->check("save(), a model with no rules is unchanged: got '$got'", 'saved' === $got);

// ----- the Image forms

const CF_ENGINES = [
    'imagetype' => 'partclone',
    'imagepartitiontype' => 'partclone',
    'imagemanage' => 'partclone',
    'compression' => 'partclone',
    'cleanBootEntries' => 'partclone',
    'wimCompress' => 'wim',
    'wimRecovery' => 'wim',
];
/**
 * The elements of an Image form, by id.
 *
 * @param string      $method the page method that prints it
 * @param string|null $engine the engine of the image an edit form shows
 *
 * @return array id => \DOMElement
 */
function cfImageForm($method, $engine = null)
{
    $GLOBALS['node'] = 'image';
    $GLOBALS['sub'] = null === $engine ? $method : 'edit';
    if (null === $engine) {
        $page = new \FOG\Pages\ImageManagement();
    } else {
        // The constructor redirects when the id names no row.
        $page = (new \ReflectionClass(\FOG\Pages\ImageManagement::class))
            ->newInstanceWithoutConstructor();
        $obj = new \ReflectionProperty($page, 'obj');
        $obj->setAccessible(true);
        $obj->setValue(
            $page,
            (new \FOG\Items\Image())->set('name', 'cf')->set('engine', $engine)
        );
    }
    ob_start();
    try {
        $page->$method();
    } finally {
        $html = ob_get_clean();
    }
    $doc = new \DOMDocument();
    @$doc->loadHTML('<?xml encoding="utf-8"?>' . $html);
    $found = [];
    foreach ((new \DOMXPath($doc))->query('//*[@id]') as $el) {
        if ($el instanceof \DOMElement) {
            $found[$el->getAttribute('id')] = $el;
        }
    }
    return $found;
}
foreach ([
    'add' => ['add', null, array_keys(CF_ENGINES)],
    'create modal' => ['addModal', null, array_keys(CF_ENGINES)],
    'edit, WIM' => ['imageGeneral', 'wim', array_keys(CF_ENGINES)],
    // Only a WIM image has the WIM rows on edit (#3384, #3578).
    'edit, Partclone' => ['imageGeneral', 'partclone', array_keys(CF_ENGINES, 'partclone', true)],
] as $label => list($method, $engine, $fields)) {
    $form = cfImageForm($method, $engine);
    $declared = [];
    // Not $id: a page constructor reads the global $id as the object to load.
    foreach ($form as $field => $el) {
        if ($el->hasAttribute('data-show-when')) {
            $declared[$field] = json_decode($el->getAttribute('data-show-when'), true);
        }
    }
    $expected = [];
    foreach ($fields as $field) {
        $expected[$field] = ['engine' => [CF_ENGINES[$field]]];
    }
    ksort($declared);
    ksort($expected);
    $t->check(
        "Image $label: each field declares its engine, got " . json_encode($declared),
        $expected === $declared
    );
    // Both engines have the Fast Startup box (#4014), so it has no rule.
    $box = $form['wimFastStartupOff'] ?? null;
    $t->check(
        "Image $label: the Fast Startup box shows for both engines and is off",
        null !== $box && 'checkbox' === $box->getAttribute('type')
        && !$box->hasAttribute('data-show-when') && !$box->hasAttribute('checked')
    );
    // A hidden field posts. A disabled one does not, so a WIM image saves Off.
    $cleanup = $form['cleanBootEntries'] ?? null;
    $enable = null === $cleanup ? '' : $cleanup->getAttribute('data-enable-when');
    $t->check(
        "Image $label: only Partclone posts the boot entry cleanup, got '$enable'",
        ['engine' => ['partclone']] === json_decode($enable, true)
    );
    $controller = $form['engine'] ?? null;
    if (null === $engine) {
        $t->check(
            "Image $label: the engine is a select",
            null !== $controller && 'select' === $controller->tagName
        );
    } else {
        $t->check(
            "Image $label: the read-only engine states its value",
            null !== $controller && 'span' === $controller->tagName
            && $engine === $controller->getAttribute('data-value')
        );
    }
}

// ----- the old toggle is gone, and the shared script is served

$web = dirname(__DIR__) . '/packages/web';
foreach (['fog.common.js', 'image/fog.image.add.js', 'image/fog.image.edit.js', 'image/fog.image.list.js'] as $file) {
    $js = (string)file_get_contents($web . '/management/js/fog/' . $file);
    $t->check(
        "$file holds no engine toggle list",
        '' !== $js && !preg_match('/[\'"]imagepartitiontype[\'"]/', $js)
    );
}
$app = FogTestHarness::getStatic('FOG\\Base\\Page', 'commonJavascripts');
$login = FogTestHarness::getStatic('FOG\\Base\\Page', 'loginJavascripts');
$script = 'js/fog/fog.conditional.fields.js';
$t->check(
    'Page.php serves the shared script to a signed-in page only',
    in_array($script, $app, true) && !in_array($script, $login, true)
    && is_file($web . '/management/' . $script)
);
// The attributes come from fieldWhen() only.
$byHand = [];
$files = new \RecursiveIteratorIterator(
    new \RecursiveDirectoryIterator($web . '/src', \FilesystemIterator::SKIP_DOTS)
);
foreach ($files as $file) {
    if ('FOGPageRender.php' !== $file->getFilename()
        && preg_match('/data-(?:show|require|enable)-when/',(string)file_get_contents($file->getPathname()))
    ) {
        $byHand[] = $file->getFilename();
    }
}
$t->check('no page writes the attributes by hand: ' . implode(', ', $byHand), [] === $byHand);

$t->finish();
