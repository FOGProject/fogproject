<?php
/**
 * No API token is issued while its longest lifetime cannot be read (#3909).
 *
 * APIToken::expiryLimit() took a failed read of FOG_API_TOKEN_MAX_DAYS for
 * "no maximum", so a token could be issued that never expires, on a server
 * whose admin had set a maximum.
 *
 * The real PDODB runs on in-memory SQLite. The token endpoint is tested on a
 * real server in tests/oauth-token-endpoint.test.php.
 *
 * Requires no database server.
 *
 * Usage: php tests/token-limit-failed-read.test.php
 * Exit status 0 = pass, 1 = fail.
 *
 * PHP version 7.4+
 *
 * @category Tests
 * @package  FOGProject
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

use FOG\Db\PDODB;
use FOG\Items\APIToken;
use FOG\Util\TokenIssueForm;

require_once __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('token-limit-failed-read');

/**
 * PDODB, with reads of the maximum that fail on request.
 */
class FailingLimitDb extends PDODB
{
    /**
     * How many of the next reads of the maximum fail.
     *
     * @var int
     */
    public $refuse = 0;
    /**
     * Whether the read fails in execute(). It fails in prepare() otherwise.
     *
     * @var bool
     */
    public $inExecute = false;
    /**
     * How many tokens the code tried to store.
     *
     * @var int
     */
    public $stored = 0;
    /**
     * Runs the statement, changed to one that fails when it is to fail.
     *
     * @param string $sql       the statement
     * @param array  $data      the values for vsprintf()
     * @param array  $paramvals the bound values
     *
     * @return PDODB
     */
    public function query($sql, $data = [], $paramvals = [])
    {
        if (1 === preg_match('/^\s*INSERT INTO `apiTokens`/', $sql)) {
            ++$this->stored;
        }
        if ($this->refuse > 0
            && false !== strpos($sql, 'FOG_API_TOKEN_MAX_DAYS')
        ) {
            --$this->refuse;
            $sql = $this->inExecute
                ? $sql . ' AND abs(-9223372036854775807 - 1) > 0'
                : str_replace('`globalSettings`', '`no_such_table`', $sql);
        }
        return parent::query($sql, $data, $paramvals);
    }
}

$t = new FogChecks();
if (!extension_loaded('pdo_sqlite')) {
    // Not a skip: this is the only test of these cases without a server.
    $t->check('pdo_sqlite is loaded', false);
    $t->finish();
}

$lite = new \PDO('sqlite::memory:');
$lite->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
$lite->exec(
    'CREATE TABLE `globalSettings` '
    . '(`settingKey` TEXT PRIMARY KEY, `settingValue` TEXT)'
);
$columns = FOG\Base\FOGCore::getClass('APIToken', '', true)['databaseFields'];
$lite->exec('CREATE TABLE `apiTokens` (`' . implode('` TEXT, `', $columns) . '` TEXT)');
FogTestHarness::setStatic(PDODB::class, '_link', $lite);
FogTestHarness::setStatic(PDODB::class, '_dbName', 'main');
$db = new FailingLimitDb();
FogTestHarness::setStatic('FOGBase', 'DB', $db);
FogTestHarness::setStatic('DatabaseManager', 'DB', $db);

/**
 * Sets the maximum, with nothing cached.
 *
 * @param string|null $days   The setting's value, null for no row.
 * @param int         $refuse How many reads of it fail.
 *
 * @return void
 */
$set = static function ($days, $refuse = 0) use ($lite, $db) {
    $lite->exec('DELETE FROM `globalSettings`');
    if (null !== $days) {
        $lite->prepare('INSERT INTO `globalSettings` VALUES (?, ?)')
            ->execute(['FOG_API_TOKEN_MAX_DAYS', $days]);
    }
    FogTestHarness::setStatic('FOGBase', '_settingsCache', []);
    $db->refuse = $refuse;
    $db->stored = 0;
};

$set('30');
$limit = APIToken::expiryLimit();
$t->check(
    'a good read gives the last day',
    1 === preg_match('/^\d{4}-\d{2}-\d{2} /', (string)$limit)
        && abs(strtotime((string)$limit) - strtotime('+30 days')) < 90000
);
foreach ([['0', '0'], ['', 'an empty value'], [null, 'a missing row']] as list($days, $what)) {
    $set($days);
    $t->check("$what is no maximum", null === APIToken::expiryLimit());
}

foreach ([false => 'prepare()', true => 'execute()'] as $inExecute => $where) {
    $db->inExecute = (bool)$inExecute;
    foreach ([1 => 'once', 2 => 'twice'] as $times => $howOften) {
        $set('30', $times);
        $t->check(
            "a read that fails $howOften in $where is not \"no maximum\"",
            APIToken::LIMIT_UNREAD === APIToken::expiryLimit()
        );
    }
    $set('30', 2);
    $t->check(
        "a token with no expiry is refused, the read fails in $where",
        APIToken::LIMIT_UNREAD === APIToken::generate(1, 'backup')
    );
    $t->check('and nothing is stored', 0 === $db->stored);
    $set('30', 2);
    $t->check(
        'a token with an expiry is refused too',
        APIToken::LIMIT_UNREAD === APIToken::generate(1, 'backup', null, '2999-01-01 00:00:00')
    );
    $t->check('and nothing is stored', 0 === $db->stored);
}
// SQLite refuses the INSERT, which is written for MySQL. That the code comes
// to it is the control for "nothing is stored".
$set(null);
APIToken::generate(1, 'backup');
$t->check('with no maximum set, a token is stored', 1 === $db->stored);

// The two web pages show the refusal and its status from here.
$text = TokenIssueForm::refusal(APIToken::LIMIT_UNREAD);
$t->check('the refusal has an error text', is_string($text) && '' !== $text);
$t->check('and is a fault of the server', 500 === TokenIssueForm::refusalCode(APIToken::LIMIT_UNREAD));
$day = date('Y-m-d', strtotime('+10 days'));
$set('30');
$good = TokenIssueForm::expiryOf($day);
$set('30', 2);
$t->check(
    'the form reads a date while the maximum cannot be read, and generate() refuses',
    null !== $good && $good === TokenIssueForm::expiryOf($day)
);

$t->finish();
