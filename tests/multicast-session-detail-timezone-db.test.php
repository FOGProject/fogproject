<?php
/**
 * The session start and UTC boundary indication in both detail responses.
 *
 * Both handlers run against real schema rows through the page test harness.
 * Requires FOG_TEST_DSN. The separate CLI test executes the polling script.
 */

use FOG\Base\FOGBase;
use FOG\Base\StorageEpoch;
use FOG\Items\MulticastSession;
use FOG\Pages\TaskManagement;

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP multicast detail timezones: FOG_TEST_DSN not set\n";
    exit(0);
}
require __DIR__ . '/lib/edit-field-db.php';

$pdo = efdBoot('mc_detail');

class MulticastDetailDbPage extends TaskManagement
{
    use EfdPageStub;
}

/**
 * Check the presentation built by each handler and the original storage row.
 *
 * @param FogChecks             $checks   The assertion collector.
 * @param MulticastDetailDbPage $page     The page under test.
 * @param \PDO                  $pdo      The scratch connection.
 * @param string                $label    The fixture name.
 * @param string|null           $stored   The original DATETIME value.
 * @param string                $expected The displayed date.
 * @param bool                  $legacy   Whether the date carries a boundary marker.
 *
 * @return void
 */
function checkMulticastStartDetail(
    FogChecks $checks,
    MulticastDetailDbPage $page,
    \PDO $pdo,
    string $label,
    ?string $stored,
    string $expected,
    bool $legacy
): void {
    $expectedNote = '';
    if ($legacy) {
        $expected .= ' *';
        $expectedNote = StorageEpoch::note();
    }

    ob_start();
    $page->multicastSession();
    $html = ob_get_clean();
    preg_match('/<span id="multicast-session-start"([^>]*)>(.*?)<\/span>/s', $html, $first);
    preg_match('/ title="([^"]*)"/', $first[1] ?? '', $title);
    $note = html_entity_decode($title[1] ?? '', ENT_QUOTES);
    $poll = [];
    try {
        $page->getMulticastSessionClients();
    } catch (EfdSent $response) {
        $poll = $response->body['session'] ?? [];
    }

    $checks->check(
        "$label leaves the stored start unchanged",
        $stored === $pdo->query('SELECT msStartDateTime FROM multicastSessions WHERE msID = 1')->fetchColumn()
    );
    // The 'iso' datetime form ends in the zone abbreviation (#3154); the
    // zone is pinned by the hour, so drop the abbreviation before comparing.
    $noZone = static function ($s) {
        return preg_replace('/ [A-Z][A-Za-z+0-9-]{0,5}( \*)?$/', '$1', (string)$s);
    };
    $checks->check(
        "$label renders the same start on the page and poll",
        isset($first[2]) && $expected === $noZone(html_entity_decode($first[2], ENT_QUOTES))
            && $expected === $noZone($poll['starttime'] ?? null)
            && html_entity_decode($first[2], ENT_QUOTES) === ($poll['starttime'] ?? null)
    );
    $checks->check(
        "$label renders the same boundary explanation",
        $expectedNote === $note && $expectedNote === ($poll['starttimeNote'] ?? '')
    );
}

$pdo->exec("SET SESSION time_zone = '+00:00'");
$pdo->exec(
    "INSERT INTO storageEpoch (seBoundary, seZone) VALUES ('2025-01-01 00:00:00', 'Europe/Berlin')"
);
FogTestHarness::setStatic('StorageEpoch', '_row', false);
// An earlier read found no row, and that starts a pause.
FogTestHarness::setStatic('FOGBase', '_nextRead', []);
$queued = (int)MulticastSession::getQueuedState();
$pdo->exec("INSERT INTO taskStates (tsID, tsName) VALUES ($queued, 'queued')");
$pdo->exec("INSERT INTO multicastSessions (msID, msName, msState, msNFSGroupID) VALUES (1, 'parent', $queued, 1)");
$update = $pdo->prepare('UPDATE multicastSessions SET msStartDateTime = ? WHERE msID = 1');
$pref = $pdo->prepare(
    'INSERT INTO userPrefs (upUserID, upKey, upValue) VALUES (1, ?, ?) '
    . 'ON DUPLICATE KEY UPDATE upValue = VALUES(upValue)'
);

$page = (new \ReflectionClass(MulticastDetailDbPage::class))->newInstanceWithoutConstructor();
$t = new FogChecks();
$_GET['sessionid'] = '1';
foreach ([
    'UTC' => ['UTC', '', '2026-07-14 10:00:00', '2026-07-14 10:00:00', false],
    'Berlin summer' => ['Europe/Berlin', '', '2026-07-14 10:00:00', '2026-07-14 12:00:00', false],
    'Berlin winter' => ['Europe/Berlin', '', '2026-01-14 10:00:00', '2026-01-14 11:00:00', false],
    'New York summer' => ['Europe/Berlin', 'America/New_York', '2026-07-14 02:00:00', '2026-07-13 22:00:00', false],
    'New York winter' => ['Europe/Berlin', 'America/New_York', '2026-01-14 02:00:00', '2026-01-13 21:00:00', false],
    'UTC override' => ['Europe/Berlin', 'UTC', '2026-07-14 10:00:00', '2026-07-14 10:00:00', false],
    'legacy summer' => ['UTC', '', '2024-07-14 10:00:00', '2024-07-14 08:00:00', true],
    'legacy winter' => ['UTC', 'America/New_York', '2024-01-14 10:00:00', '2024-01-14 04:00:00', true],
    'inside uncertainty band' => ['UTC', '', '2025-01-02 01:59:59', '2025-01-02 00:59:59', true],
    'at band cutoff' => ['Europe/Berlin', '', '2025-01-02 02:00:00', '2025-01-02 03:00:00', false],
    'missing' => ['Europe/Berlin', '', null, '', false],
] as $label => [$zone, $override, $stored, $expected, $legacy]) {
    $update->execute([$stored]);
    $pref->execute([FOGBase::TIMEZONE_PREF, $override]);
    // These cases pin the TIME, so pin the 24-hour ISO format too (#3154).
    $pref->execute([FOGBase::TIME_FORMAT_PREF, 'iso']);
    FogTestHarness::setStatic('FOGBase', 'TimeZone', $zone);
    FOGBase::forgetDisplayPreferences();
    checkMulticastStartDetail($t, $page, $pdo, $label, $stored, $expected, $legacy);
}

$t->finish();
