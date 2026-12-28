#!/bin/bash
#
# Pins writeFogConfig(), the one generator of the config file for the
# installer (configureHttpd) and for copybacktrunk.sh.
#
# What it proves
#   (a) two calls with the same token write identical bytes;
#   (b) the output equals tests/fixtures/config-writer-golden.txt (.txt so the
#       PHP lints skip it: it must keep the template's own "PHP Version 5"
#       header byte for byte), which was
#       produced by the inline code configureHttpd() had before the function
#       was extracted, from the same fixture values (all fake);
#   (c) the output is valid PHP, and new Config() defines the storage account;
#   (d) the token passed in is the token in the file.
#
# The function is sourced from lib/common/functions.sh, not restated. The
# network helpers are stubbed so the result does not depend on this host.
# Every value is a fixture. Nothing is printed from the generated file.
#
# Usage: bash tests/config-writer.test.sh
# Exit 0 = pass, 1 = fail.

set -uo pipefail

repo="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
fn="$repo/lib/common/functions.sh"
golden="$repo/tests/fixtures/config-writer-golden.txt"
[[ -r $fn ]] || { echo "FAIL: cannot read $fn"; exit 1; }
[[ -r $golden ]] || { echo "FAIL: cannot read $golden"; exit 1; }

work=$(mktemp -d) || exit 1
trap 'rm -rf "$work"' EXIT

failures=0
note() { echo "FAIL: $*"; failures=$((failures + 1)); }

token=0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef

# Run in a subshell so the fixture environment and the stubs stay here.
gen() {
    (
        # shellcheck disable=SC1090
        # functions.sh reads an unset variable at load (ipxe_syslinux_dirs),
        # so it cannot be sourced under set -u. Callers outside the installer
        # source it with nounset off.
        set +u
        . "$fn" >/dev/null
        set -u
        getCidr() { echo 24; }
        cidr2mask() { echo 255.255.255.0; }
        mask2network() { echo 192.0.2.0; }
        DB_host=localhost DB_name=fogfixture DB_user=fixtureuser
        DB_password="fixture-pa'ss\\x"
        NET_interface=fixeth0 NET_fog_server_ip=192.0.2.10
        SVC_user=fixturesvc SVC_password=fixture-svc-pass
        webdirdest=/var/www/fixture tftpdirdst=/tftpboot-fixture
        snapindir=/opt/fixture/snapins
        STORAGE_image_share_path=/images-fixture
        storageLocationCapture=/images-fixture/dev WEB_root=/fog/
        writeFogConfig "$1" "$2"
    )
}

gen "$work/one.php" "$token" >"$work/out1" 2>&1 \
    || { note "writeFogConfig failed"; head -5 "$work/out1"; }
[[ -s $work/one.php ]] || note "writeFogConfig wrote no file"
[[ -s $work/out1 ]] && note "writeFogConfig printed output"
gen "$work/two.php" "$token" >/dev/null 2>&1

# (a)
cmp -s "$work/one.php" "$work/two.php" \
    || note "(a) two calls with one token differ"

# (b)
cmp -s "$work/one.php" "$golden" \
    || note "(b) output differs from the pre-refactor golden file"

# (c)
php -l "$work/one.php" >/dev/null 2>&1 || note "(c) php -l failed"
got=$(php -r 'global $node; $node = "x"; require $argv[1]; new Config(); var_export(defined("STORAGE_FTP_USERNAME"));' "$work/one.php" 2>/dev/null)
[[ $got == true ]] || note "(c) STORAGE_FTP_USERNAME not defined (got '$got')"

# (d)
other=fedcba9876543210fedcba9876543210fedcba9876543210fedcba9876543210
gen "$work/three.php" "$other" >/dev/null 2>&1
for pair in "$work/one.php:$token" "$work/three.php:$other"; do
    f=${pair%%:*}
    want=${pair#*:}
    got=$(php -r 'global $node; $node = "x"; require $argv[1]; new Config(); echo FOG_SCHEMA_INSTALL_TOKEN;' "$f" 2>/dev/null)
    [[ $got == "$want" ]] || note "(d) token in $(basename "$f") is not the one passed"
done

if [[ $failures -eq 0 ]]; then
    echo "PASS: writeFogConfig is deterministic, matches the golden file, and carries the token"
    exit 0
fi
echo "$failures failure(s)"
exit 1
