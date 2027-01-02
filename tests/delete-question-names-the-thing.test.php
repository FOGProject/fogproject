<?php
/**
 * The delete dialog of an edit page names the thing as the page does (#3901).
 *
 * It put the node name in the sentence: "delete this hardwaremodel", "delete
 * this ipxe". This renders the real FOGPage::deleteModal() for each core node
 * whose edit page draws it. The nodes come from the page files, so a new page
 * needs a phrase here and in FOGPage::_deleteQuestion().
 *
 * Usage: php tests/delete-question-names-the-thing.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('delete-question');
FogTestHarness::fakeDb();

$t = new FogChecks();

/**
 * A page of any node, with an item that has only a name.
 */
class DeleteQuestionPage extends \FOG\Base\FOGPage
{
    public function __construct()
    {
        $this->obj = new class {
            public function get($key)
            {
                return 'name' === $key ? 'T580' : '';
            }
        };
    }
    public function modal()
    {
        return $this->deleteModal();
    }
}

$names = [
    'bundle' => 'bundle',
    'certificate' => 'client certificate',
    'group' => 'group',
    'hardwaremanufacturer' => 'hardware manufacturer',
    'hardwaremodel' => 'hardware model',
    'host' => 'host',
    'image' => 'image',
    'ipxe' => 'iPXE menu item',
    'printer' => 'printer',
    'regprofile' => 'registration profile',
    'role' => 'role',
    'site' => 'site',
    'snapin' => 'snapin',
    'software' => 'software',
    'storagegroup' => 'storage group',
    'storagenode' => 'storage node',
    'syncpath' => 'storage sync item',
    'user' => 'user',
    'usergroup' => 'user group',
    'winpe' => 'WinPE boot media',
];

$drawn = [];
foreach (glob(dirname(__DIR__) . '/packages/web/src/Pages/*Management.php') as $file) {
    if (preg_match('/->(renderGeneralForm|deleteModal)\(/', (string)file_get_contents($file))) {
        $drawn[] = strtolower(basename($file, 'Management.php'));
    }
}
sort($drawn);
$t->check(
    'every page that draws the dialog has a name here, got ' . json_encode($drawn),
    array_keys($names) === $drawn
);

// A plugin's node is not in the list of FOGPage. It keeps the node name.
foreach ($names + ['someplugin' => 'someplugin'] as $node => $name) {
    $GLOBALS['node'] = $node;
    $html = (new DeleteQuestionPage())->modal();
    $t->check(
        "$node: the dialog asks about this $name",
        false !== strpos($html, 'Confirm you would like to delete this ' . $name . '<')
    );
}

// A translator gets the whole phrase, not a noun to put in a sentence.
$source = (string)file_get_contents(dirname(__DIR__) . '/packages/web/src/Base/FOGPage.php');
foreach ($names as $node => $name) {
    $t->check(
        "$node: the phrase is one msgid",
        false !== strpos($source, "_('Confirm you would like to delete this $name')")
    );
}

$t->finish();
