#!/bin/bash
#
# Guards the owner of the Kea sample that writeKeaSample() leaves in the web
# folder (GH-3731).
#
#   tests/installer-kea-sample-owner.test.sh
#
# The installer gives the web folder to the web server user, then writes the
# sample as root. So the sample was the one file there that belonged to root.
#
# The web server user owns that folder, so it can put a link at the sample's
# name. The write and the owner change must not follow it.
#
# The real writeKeaSample() writes into a temporary folder. chown is a stub
# that records its arguments. No install, no network, no root.
#
# Exit status 0 = pass, 1 = fail.

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
REPO="$(cd "$HERE/.." && pwd)"
FUNCS="$REPO/lib/common/functions.sh"

[[ -f $FUNCS ]] || { echo "ERROR: $FUNCS not found" >&2; exit 1; }

WORK="$(mktemp -d)"
trap 'rm -rf "$WORK"' EXIT

PASS=0
FAIL=0
ok()  { PASS=$((PASS + 1)); printf '  ok    %s\n' "$1"; }
bad() { FAIL=$((FAIL + 1)); printf '  FAIL  %s\n' "$1"; }
is()  { [[ "$1" == "$2" ]] && ok "$3" || bad "$3 (expected '$2', got '$1')"; }

# shellcheck source=/dev/null
. "$FUNCS" >/dev/null 2>&1

chown() { echo "$*" >> "$WORK/chown.log"; }
# The address helpers need a real interface. The subnet is not under test
# here: tests/installer-subnet-detection.test.sh covers it.
interface2broadcast() { echo 10.0.45.255; }

error_log="$WORK/error.log"
apacheuser=webuser
NET_interface=ens33
NET_fog_server_ip=10.0.45.2
NET_subnet_mask=255.255.255.0
webdirdest="$WORK/web/"
target="$WORK/web/kea-dhcp4.conf.fog-sample"
mkdir -p "$WORK/web"

echo "a new sample:"
: > "$WORK/chown.log"
writeKeaSample >/dev/null 2>&1
[[ -s $target ]] && ok "the sample is written" || bad "the sample is written"
is "$(cat "$WORK/chown.log")" "-h webuser:webuser $target" "the web server user gets the sample, and nothing else changes owner"

echo "a second run:"
echo stale > "$target"
writeKeaSample >/dev/null 2>&1
grep -q '"Dhcp4"' "$target" && ok "the old sample is replaced" || bad "the old sample is replaced"

echo "a link at the sample's name:"
echo keep > "$WORK/victim"
rm -f "$target"
ln -s "$WORK/victim" "$target"
writeKeaSample >/dev/null 2>&1
is "$(cat "$WORK/victim")" keep "the link's target is not written"
[[ -f $target && ! -L $target ]] && ok "the link is replaced by the sample" || bad "the link is replaced by the sample"

echo
echo "installer-kea-sample-owner: $PASS passed, $FAIL failed"
[[ $FAIL -eq 0 ]]
