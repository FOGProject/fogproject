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
# An older FOS has no such asset. That is normal, so nothing is printed.
for old in '{"tag_name":"old-release","assets":[]}' '{"tag_name":"old-release","assets":[{"name":"bzImage"}]}'; do
    said=$(_publishFwupdEfi "$old" "$scratch")
    [[ -z $said && ! -e $dest/fwupdx64.efi ]] || { echo "FAIL: an older FOS printed: $said"; exit 1; }
done
# Release data that cannot be used is named, and the install goes on.
unusable=(
    '' 'null' '[]' '<html>502</html>'
    '{"message":"API rate limit exceeded for 192.0.2.1."}'
    '{"tag_name":"release-test"}'
    '{"tag_name":"release-test","assets":null}'
    '{"tag_name":"release-test","assets":{}}'
    '{"tag_name":null,"assets":[]}'
    '{"tag_name":"../release","assets":[]}'
)
for data in "${unusable[@]}"; do
    said=$(_publishFwupdEfi "$data" "$scratch")
    [[ $said == ' * NVRAM firmware helper unavailable: GitHub gave no usable release data. '* ]] ||
        { echo "FAIL: release data '$data' printed: '$said'"; exit 1; }
done
# After unusable release data, the helper in this run's web backup goes back
# when it verifies against the current anchor.
limited='{"message":"API rate limit exceeded for 192.0.2.1."}'
version=1.9.0.1
DB_backup_path="$scratch/backup/"
backup="$scratch/backup/fog_web_$version.BACKUP/service/ipxe/firmware"
# The backup path that _backupWebTree() writes is the one read here.
grep -qF 'local backup="${DB_backup_path%/}/fog_web_${version}.BACKUP"' "$root/lib/common/functions.sh" ||
    { echo "FAIL: _backupWebTree() uses another backup path"; exit 1; }
gone() { # <name> <release data> <what the line starts with, or empty for silence>
    said=$(_publishFwupdEfi "$2" "$scratch")
    [[ ! -e $dest/fwupdx64.efi ]] || { echo "FAIL: $1: the helper is published"; exit 1; }
    [[ -n $3 && $said == "$3"* || -z $3 && -z $said ]] || { echo "FAIL: $1 printed: '$said'"; exit 1; }
}
unavailable=' * NVRAM firmware helper unavailable: GitHub gave no usable release data. '
mkdir -p "$backup"
printf 'signed from earlier fixture\n' > "$backup/fwupdx64.efi"
said=$(_publishFwupdEfi "$limited" "$scratch")
[[ $said == ' * NVRAM firmware helper not updated: GitHub gave no usable release data. The earlier helper is kept. '* ]] &&
    cmp -s "$backup/fwupdx64.efi" "$dest/fwupdx64.efi" &&
    [[ $(stat -c %a "$dest") == 755 && $(stat -c %a "$dest/fwupdx64.efi") == 644 ]] ||
    { echo "FAIL: the earlier helper is not kept: '$said'"; exit 1; }
[[ -z $(find "$scratch" -maxdepth 1 -name 'fwupd-efi.*') ]] || { echo "FAIL: a private copy is left"; exit 1; }
gone 'a readable release without the asset' '{"tag_name":"old-release","assets":[]}' ''
(
    _secureBootAnchorPem() { printf '%s\n' "$scratch/other.pem"; }
    gone 'a helper of another anchor' "$limited" "$unavailable"
)
(
    _secureBootAnchorPem() { return 1; }
    gone 'no anchor' "$limited" "$unavailable"
)
(
    mktemp() { return 1; }
    gone 'a failed mktemp' "$limited" "$unavailable"
)
(
    install() { [[ $1 == -d ]] || { printf 'part' > "${!#}"; return 1; }; command mkdir -p "${!#}"; }
    gone 'a failed install' "$limited" "$unavailable"
)
(
    unset DB_backup_path
    gone 'no backup path' "$limited" "$unavailable"
)
mv "$backup/fwupdx64.efi" "$scratch/earlier.efi"
ln -s "$scratch/earlier.efi" "$backup/fwupdx64.efi"
gone 'a link in the backup' "$limited" "$unavailable"
rm "$backup/fwupdx64.efi"
mkdir "$scratch/linked"
mv "$scratch/earlier.efi" "$scratch/linked/fwupdx64.efi"
rmdir "$backup"
ln -s "$scratch/linked" "$backup"
gone 'a linked folder in the backup' "$limited" "$unavailable"
rm -r "$scratch/backup"
gone 'no backup' "$limited" "$unavailable"
# The asset is there, but its checksum is missing or listed twice.
one='{"name":"fwupdx64.efi","digest":"sha256:'$hash'"}'
for assets in '{"name":"fwupdx64.efi","digest":null}' "$one,$one"; do
    said=$(_publishFwupdEfi "{\"tag_name\":\"release-test\",\"assets\":[$assets]}" "$scratch")
    [[ $said == ' * NVRAM firmware helper unavailable: the release gives no usable checksum. '* ]] ||
        { echo "FAIL: assets '$assets' printed: '$said'"; exit 1; }
done
[[ ! -e $dest/fwupdx64.efi ]]
printf 'wrong fixture\n' > "$fixture"
_publishFwupdEfi "$release" "$scratch"
[[ ! -e $dest/fwupdx64.efi ]]
printf 'fixed fixture\n' > "$fixture"
sbverify() { return 1; }
_publishFwupdEfi "$release" "$scratch"
[[ ! -e $dest/fwupdx64.efi ]]
# This server signs the helper, so a copy in the checkout must stay untracked.
git -C "$root" check-ignore -q packages/web/service/ipxe/firmware/fwupdx64.efi ||
    { echo "FAIL: .gitignore does not cover the signed helper"; exit 1; }
echo "fwupd-efi installer signing, missing asset, release data, digest and verification cases passed"
