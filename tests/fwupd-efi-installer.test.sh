#!/usr/bin/env bash
set -euo pipefail

root=$(cd "$(dirname "$0")/.." && pwd)
scratch=$(mktemp -d) || exit 1
trap 'rm -rf -- "$scratch"' EXIT
awk '/^_publishFwupdEfi\(\) \(/ { copy=1 } copy { print } copy && /^\)$/ { exit }' \
    "$root/lib/common/functions.sh" > "$scratch/installer.bash"
. "$scratch/installer.bash"

webdirdest="$scratch/web"
dest="$webdirdest/service/ipxe/firmware"
PKI_sb_codesign_key="$scratch/server.key"
PKI_sb_codesign_cert="$scratch/server.pem"
inetConnectTimeout=2
inetMaxTime=4
error_log="$scratch/log"
fixture="$scratch/source.efi"
printf 'fixed fixture\n' > "$fixture"
hash=$(sha256sum "$fixture")
hash=${hash%% *}
release=$(printf '{"tag_name":"release-test","assets":[{"name":"fwupdx64.efi","digest":"sha256:%s"}]}' "$hash")

_secureBootCertPem() { printf '%s\n' "$PKI_sb_codesign_cert"; }
_secureBootAnchorPem() { printf '%s\n' "$scratch/anchor.pem"; }
curl() {
    local output=
    while (( $# )); do
        if [[ $1 == -o ]]; then output=$2; shift; fi
        shift
    done
    cp "$fixture" "$output"
}
sbsign() {
    [[ $1 == --key && $2 == "$PKI_sb_codesign_key" &&
        $3 == --cert && $4 == "$PKI_sb_codesign_cert" &&
        $5 == --addcert && $6 == "$scratch/anchor.pem" && $7 == --output ]] || return 1
    printf 'signed from %s\n' "$(<"$9")" > "$8"
}
sbverify() {
    [[ $1 == --cert && $2 == "$scratch/anchor.pem" ]] && grep -q '^signed from ' "$3"
}
# The test runner is unprivileged. Preserve every install option except owner.
install() {
    local -a args=()
    while (( $# )); do
        case $1 in -o|-g) shift ;; *) args+=("$1") ;; esac
        shift
    done
    command install "${args[@]}"
}

_publishFwupdEfi "$release" "$scratch"
grep -qx 'signed from fixed fixture' "$dest/fwupdx64.efi"
_publishFwupdEfi '{"tag_name":"old-release","assets":[]}' "$scratch"
[[ ! -e $dest/fwupdx64.efi ]]
printf 'wrong fixture\n' > "$fixture"
_publishFwupdEfi "$release" "$scratch"
[[ ! -e $dest/fwupdx64.efi ]]
printf 'fixed fixture\n' > "$fixture"
sbverify() { return 1; }
_publishFwupdEfi "$release" "$scratch"
[[ ! -e $dest/fwupdx64.efi ]]
echo "fwupd-efi installer signing, missing asset, digest and verification cases passed"
