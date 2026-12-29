#!/bin/bash
#
# The pure parts of the FOG WinPE script (#3029 phase 2, U4), on pwsh.
#
#   bash tests/winpe-script.test.sh
#
# packages/web/service/winpe/fogwinpe.ps1 runs in WinPE (Windows
# PowerShell 5.1). Its pure functions make no Windows call, so they run on
# pwsh (PowerShell 7) here: tests/winpe/fogwinpe.Tests.ps1 dot-sources the
# script and checks the disk guard, the size guard, the integrity guard, the
# TLS pin guard and the capture safety guard, with plain asserts (no Pester).
#
# Two goldens come from the server's own code, so the script and the server
# cannot drift:
#   - the SPKI pin of three certificates (RSA v3, EC P-256, RSA v1), as
#     FosTlsPin computes it (the private _pinOfPem(), by reflection);
#   - a hostinfo.php reply printed with hostinfo.php's own printf and
#     quoting, with a quote, a newline and an empty value in it.
#     The printf format is read from service/hostinfo.php, so a change
#     there shows here.
#
# pwsh: GitHub's ubuntu-latest runner ships it. Without it the test skips
# locally and FAILS in CI ($CI set), so CI can never pass by skipping.
#
# Exit status 0 = pass (or a local skip), 1 = fail.

here="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
repo="$(cd "$here/.." && pwd)"
script="$repo/packages/web/service/winpe/fogwinpe.ps1"
fixtures="$here/fixtures/winpe"
hostinfo="$repo/packages/web/service/hostinfo.php"

if ! command -v pwsh >/dev/null 2>&1; then
    if [[ -n ${CI-} ]]; then
        echo "FAIL: pwsh is missing; CI must run the WinPE script tests"
        exit 1
    fi
    echo "SKIP: pwsh is not installed"
    exit 0
fi
if [[ ! -f $script ]]; then
    echo "FAIL: $script is missing"
    exit 1
fi

work="$(mktemp -d)" || exit 1
trap 'rm -rf "$work"' EXIT

# FosTlsPin's pin of each fixture certificate.
if ! php -r '
    require $argv[1];
    $pin = new ReflectionMethod("FOG\\Boot\\FosTlsPin", "_pinOfPem");
    $pin->setAccessible(true);
    $out = [];
    foreach (array_slice($argv, 3) as $file) {
        $key = openssl_pkey_get_public(file_get_contents($argv[2] . "/" . $file));
        $details = $key ? openssl_pkey_get_details($key) : false;
        if (!is_array($details) || empty($details["key"])) {
            fwrite(STDERR, "no public key in $file\n");
            exit(1);
        }
        $out[$file] = $pin->invoke(null, $details["key"]);
    }
    echo json_encode($out);
' "$repo/packages/web/src/Boot/FosTlsPin.php" "$fixtures" rsa-v3.pem ec-p256.pem rsa-v1.pem > "$work/pins.json"; then
    echo "FAIL: FosTlsPin could not pin the fixture certificates"
    exit 1
fi

# hostinfo.php's printf, read from the file, applied to values like the
# real reply's: a quote, a newline, an empty value, a token.
format=$(awk '/^[[:space:]]*printf\($/ { getline; print; exit }' "$hostinfo" | sed -e 's/^[[:space:]]*//' -e 's/,[[:space:]]*$//')
if [[ $format != '"[[ -z $%s ]] && export %s='"'%s'"'\n"' ]]; then
    echo "FAIL: the printf format of service/hostinfo.php changed ($format); update this test and the script's parser"
    exit 1
fi
if ! php -r '
    $values = [
        "type" => "down",
        "imgid" => "14",
        "mac" => "52:54:00:30:29:03",
        "fdrive" => "",
        "imagename" => "Tom'"'"'s \"Win 11\" image",
        "imagedesc" => "line one\nline two\n[[ -z \$x ]] && export x='"'"'evil'"'"'",
        "hostname" => "w3029-src",
        "fogcontenturl" => "https://10.255.22.2/fog/service/content.php",
        "fogcontentpin" => "C1pD074JIVbUXlu9I6JfzXYQ2HsLGOSW4fJzyrQE6Eo=",
        "fogcontenttoken" => str_repeat("ab", 32),
        "fogcontentmanifest" => str_repeat("0f", 32),
        "fogreporttoken" => str_repeat("cd", 32),
        "isdebug" => "yes",
        "shutdown" => "1",
        "ignorepg" => "1",
        "trailing" => "ends with a quote'"'"'",
    ];
    $reply = "";
    foreach ($values as $key => $val) {
        $reply .= sprintf("[[ -z \$%s ]] && export %s=\x27%s\x27\n", $key, $key, str_replace("\x27", "\x27\\\x27\x27", $val));
    }
    file_put_contents($argv[1], $reply);
    file_put_contents($argv[2], json_encode($values));
' "$work/hostinfo.txt" "$work/hostinfo.json"; then
    echo "FAIL: could not print the hostinfo reply"
    exit 1
fi

FOGWINPE_SCRIPT="$script" \
FOGWINPE_FIXTURES="$fixtures" \
FOGWINPE_PINS="$work/pins.json" \
FOGWINPE_HOSTINFO="$work/hostinfo.txt" \
FOGWINPE_HOSTINFO_WANT="$work/hostinfo.json" \
    pwsh -NoProfile -NonInteractive -File "$here/winpe/fogwinpe.Tests.ps1" > "$work/out.txt" 2>&1
rc=$?
cat "$work/out.txt"
if [[ $rc -ne 0 ]]; then
    echo "FAIL: tests/winpe/fogwinpe.Tests.ps1 exited $rc"
    exit 1
fi
echo "PASS"
