<?php
/**
 * The decision behind the fog-agent's reported machine name, pinned.
 *
 * ReportedName::apply() renames a host to the name the agent reports, only
 * when FOG_AGENT_NAME_FROM_CLIENT is on. The whole decision lives in
 * ReportedName::decide(), a static function that reads and writes nothing, so
 * this test drives it without a database. The rename write and the audit
 * dedupe are the thin shell around it and need a server; they are not run
 * here.
 *
 * Cases: setting off; Hostname Changer on; a seat that is not the directory
 * seat; AD join on in FOG; an FQDN cut to the short name; a change of case
 * only; an unsafe name; a name another host has; a taken check that cannot
 * read (no rename, no refusal); a good name; and that the cheap tests run
 * before every callable.
 *
 * DB-free.
 *
 * Usage: php tests/agent-reported-name.test.php
 * Exit status 0 = pass, 1 = fail.
 */

namespace {
    // Stand-in for the base class the target extends; decide() uses none of it.
    abstract class StubFOGBase
    {
    }
    class_alias('StubFOGBase', 'FOG\\Base\\FOGBase');
}

namespace {
    use FOG\Agent\ReportedName;

    require_once dirname(__DIR__) . '/packages/web/src/Agent/ReportedName.php';

    $failures = 0;
    $checks = 0;
    $check = function ($name, $expected, $actual) use (&$failures, &$checks) {
        $checks++;
        if ($expected === $actual) {
            return;
        }
        $failures++;
        fwrite(STDERR, sprintf("  FAIL %s\n    expected %s\n    got      %s\n", $name, var_export($expected, true), var_export($actual, true)));
    };

    $yes = function () {
        return true;
    };
    $no = function () {
        return false;
    };
    // The real rule apply() uses, so the refusals below test it.
    $safe = function ($name) {
        return ReportedName::isMachineName($name);
    };
    // The names another host holds.
    $taken = function ($name) {
        return 'LAB-TAKEN' === strtoupper($name);
    };
    $decide = function (array $over = []) use ($safe, $taken, $yes, $no) {
        $a = $over + [
            'enabled' => true,
            'reported' => 'LAB-NEW',
            'current' => 'LAB-OLD',
            'seat' => $yes,
            'cap' => $no,
            'ad' => $no,
            'safe' => $safe,
            'taken' => $taken,
        ];
        // 'directory' and 'activation' share the hostnamechanger module, so
        // State::capabilities() lists 'hostname' for them as well; 'cap' is
        // the callable apply() builds from that list.
        return ReportedName::decide(
            $a['enabled'],
            $a['reported'],
            $a['current'],
            $a['seat'],
            $a['cap'],
            $a['ad'],
            $a['safe'],
            $a['taken']
        );
    };

    $check('good name renames', ['do' => 'rename', 'name' => 'LAB-NEW'], $decide());
    $check('setting off: no rename', ['do' => 'none'], $decide(['enabled' => false]));
    $check('hostname capability: no rename', ['do' => 'none'], $decide(['cap' => $yes]));
    $check('not the directory seat: no rename', ['do' => 'none'], $decide(['seat' => $no]));
    $check(
        'AD join on in FOG is refused',
        ['do' => 'refuse', 'name' => 'LAB-NEW', 'reason' => 'the host has AD join on in FOG'],
        $decide(['ad' => $yes])
    );
    $check('FQDN cut to the short name', ['do' => 'rename', 'name' => 'LAB-NEW'], $decide(['reported' => ' LAB-NEW.corp.example.com ']));
    $check('case-only change: no rename', ['do' => 'none'], $decide(['reported' => 'lab-old']));
    $check('FQDN that differs by case only: no rename', ['do' => 'none'], $decide(['reported' => 'lab-old.corp.example']));
    $check('empty name: no rename', ['do' => 'none'], $decide(['reported' => '   ']));
    $check('non-string name: no rename', ['do' => 'none'], $decide(['reported' => ['LAB-NEW']]));
    $check('missing name: no rename', ['do' => 'none'], $decide(['reported' => null]));
    $check('a leading dot leaves nothing: no rename', ['do' => 'none'], $decide(['reported' => '.corp']));
    $check(
        'unsafe name is refused',
        ['do' => 'refuse', 'name' => 'BAD NAME', 'reason' => 'not a valid host name'],
        $decide(['reported' => 'BAD NAME'])
    );
    $check(
        'too long a name is refused',
        ['do' => 'refuse', 'name' => 'ABCDEFGHIJKLMNOP', 'reason' => 'not a valid host name'],
        $decide(['reported' => 'ABCDEFGHIJKLMNOP'])
    );
    // Characters Host::isHostnameSafe() allows but no machine name holds
    // (the lab run renamed a host to 'bad_name!' before this rule).
    foreach (['bad_name!', "o'brien", 'a{b}', 'pc~1', 'pc_1', '-lead', 'trail-'] as $bad) {
        $check(
            "machine-name rule refuses $bad",
            ['do' => 'refuse', 'name' => $bad, 'reason' => 'not a valid host name'],
            $decide(['reported' => $bad])
        );
    }
    // \z, not $: PCRE's $ also matches before a final newline.
    $check('machine-name rule refuses a trailing newline', false, ReportedName::isMachineName("abc\n"));
    $check('a 15-character name renames', ['do' => 'rename', 'name' => 'ABCDEFGHIJKLM-1'], $decide(['reported' => 'ABCDEFGHIJKLM-1']));
    $check('a 1-character name renames', ['do' => 'rename', 'name' => 'A'], $decide(['reported' => 'A']));
    $check(
        'a name another host has is refused',
        ['do' => 'refuse', 'name' => 'lab-taken', 'reason' => 'another host has that name'],
        $decide(['reported' => 'lab-taken'])
    );
    // A taken check that errors returns null: fail closed, no rename, and not
    // a refusal (so no audit row).
    $check(
        'an unreadable taken check: no rename, no refusal',
        ['do' => 'unreadable', 'name' => 'LAB-NEW'],
        $decide(['taken' => function ($name) {
            return null;
        }])
    );

    // The cheap tests run before every callable: a poll with nothing to do
    // asks nothing. Each callable counts its calls.
    $asked = 0;
    $countYes = function () use (&$asked) {
        $asked++;
        return true;
    };
    $countNo = function () use (&$asked) {
        $asked++;
        return false;
    };
    $countName = function ($name) use (&$asked) {
        $asked++;
        return true;
    };
    $spy = ['seat' => $countYes, 'cap' => $countNo, 'ad' => $countNo, 'safe' => $countName, 'taken' => $countName];
    $decide(['enabled' => false] + $spy);
    $decide(['reported' => '  '] + $spy);
    $decide(['reported' => ['x']] + $spy);
    $decide(['reported' => 'lab-old'] + $spy);
    $decide(['reported' => 'LAB-OLD.corp'] + $spy);
    $check('no callable runs before the cheap tests pass', 0, $asked);

    // Past the cheap tests, a gate that stops the decision stops the later
    // callables: a non-directory seat asks nothing else.
    $asked = 0;
    $decide(['seat' => $no, 'cap' => $countYes, 'ad' => $countYes, 'safe' => $countName, 'taken' => $countName]);
    $decide(['cap' => $yes, 'ad' => $countYes, 'safe' => $countName, 'taken' => $countName]);
    $decide(['ad' => $yes, 'safe' => $countName, 'taken' => $countName]);
    $check('a stopped gate asks no later callable', 0, $asked);

    $check('normalize trims and cuts at the first dot', 'host', ReportedName::normalize("  host.a.b \n"));

    if ($failures) {
        fwrite(STDERR, "FAILED: $failures of $checks checks\n");
        exit(1);
    }
    echo "OK: $checks checks\n";
}
