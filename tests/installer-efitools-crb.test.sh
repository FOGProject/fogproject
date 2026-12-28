#!/bin/bash
#
# The efitools build must enable CRB for its build dependencies.
#
#   tests/installer-efitools-crb.test.sh
#
# GH-2582. efitools has no package on EL9, so _ensureEfitools() builds it. Its
# build dependencies gnu-efi-devel and help2man live in CRB, and the installer
# enabled only EPEL, so on Rocky 9 dnf answered "Unable to find a match" and
# the build failed. _enableCrbForEfitools() is EXECUTED here against stand-ins
# for the package installer, the repo enabler and subscription-manager, with an
# os-release file written per case. It must:
#
#   - enable `crb` on Rocky, Alma and CentOS Stream 9 and later;
#   - enable codeready-builder-for-rhel-<N>-<arch>-rpms on RHEL;
#   - print why, and still return 0, when enabling fails (the skip stays
#     non-fatal);
#   - touch nothing on Fedora, Debian family, or a release before 9.
#
# The call site is checked textually: a correct helper that _ensureEfitools()
# never calls leaves the bug in place.
#
# No root, no network, no dnf.
#
# Usage: bash tests/installer-efitools-crb.test.sh
# Exit status 0 = pass, 1 = fail.

root=$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")/.." && pwd)
functions="$root/lib/common/functions.sh"

pass=0
fail=0

check() {
    if [[ $2 -eq 0 ]]; then
        pass=$((pass + 1))
    else
        fail=$((fail + 1))
        printf '  FAIL  %s\n' "$1"
    fi
}

lift() {
    awk -v fn="$1" '
        $0 ~ "^" fn "\\(\\) \\{" { grab = 1 }
        grab { print }
        grab && /^\}/ { exit }
    ' "$functions"
}

snippet=$(lift _enableCrbForEfitools)
if ! grep -q '^_enableCrbForEfitools() {' <<< "$snippet"; then
    echo "FAIL: could not find _enableCrbForEfitools() in lib/common/functions.sh." >&2
    exit 1
fi
eval "$snippet"

work=$(mktemp -d) || exit 1
trap 'rm -rf "$work"' EXIT
error_log="$work/error.log"
calls="$work/calls"

# Stand-ins. Each records its call; STUB_FAIL names the one that fails.
pkginst() { echo "install $*" >> "$calls"; [[ $STUB_FAIL != install ]]; }
repoen() { echo "enable $*" >> "$calls"; [[ $STUB_FAIL != enable ]]; }
subscription-manager() { echo "sm $*" >> "$calls"; [[ $STUB_FAIL != sm ]]; }
uname() { echo "x86_64"; }
packageinstaller=pkginst
repoenable=repoen

# run <id> <version_id> [fail-stage]: prints the helper's output; sets rc.
run() {
    printf 'ID="%s"\nVERSION_ID="%s"\n' "$1" "$2" > "$work/os-release"
    : > "$calls"
    out=$(osReleaseFile="$work/os-release" STUB_FAIL="$3" _enableCrbForEfitools 2>&1)
    rc=$?
    # The stand-ins ran in a subshell; their record is in the file.
    got=$(cat "$calls")
}

for id in rocky almalinux centos; do
    run $id 9.9
    check "$id 9: CRB is enabled" "$([[ $got == *"enable crb"* ]]; echo $?)"
    check "$id 9: dnf-plugins-core is installed first" \
        "$([[ $got == *"install dnf-plugins-core"* ]]; echo $?)"
    check "$id 9: success is silent and returns 0" "$([[ -z $out && $rc -eq 0 ]]; echo $?)"
done

run rocky 10.0
check "rocky 10: CRB is enabled" "$([[ $got == *"enable crb"* ]]; echo $?)"

run rhel 9.4
check "rhel 9: codeready-builder repo is enabled via subscription-manager" \
    "$([[ $got == *"sm repos --enable codeready-builder-for-rhel-9-x86_64-rpms"* ]]; echo $?)"
check "rhel 9: dnf config-manager is not used" "$([[ $got != *"enable crb"* ]]; echo $?)"

run rocky 9.9 enable
check "rocky 9, enable fails: says why" "$([[ $out == *"Could not enable the CRB"* ]]; echo $?)"
check "rocky 9, enable fails: still returns 0" "$([[ $rc -eq 0 ]]; echo $?)"

run rocky 9.9 install
check "rocky 9, plugin install fails: says why" "$([[ $out == *"Could not enable the CRB"* ]]; echo $?)"
check "rocky 9, plugin install fails: still returns 0" "$([[ $rc -eq 0 ]]; echo $?)"

run rhel 9.4 sm
check "rhel 9, subscription-manager fails: names the repo" \
    "$([[ $out == *"codeready-builder-for-rhel-9-x86_64-rpms"* ]]; echo $?)"
check "rhel 9, subscription-manager fails: still returns 0" "$([[ $rc -eq 0 ]]; echo $?)"

for pair in "fedora 41" "debian 12" "ubuntu 24" "rocky 8.10"; do
    run $pair
    check "${pair}: nothing is run" "$([[ -z $got && $rc -eq 0 ]]; echo $?)"
done

body=$(lift _ensureEfitools | grep -vE '^[[:space:]]*#')
check "_ensureEfitools() calls _enableCrbForEfitools" \
    "$(grep -q '_enableCrbForEfitools' <<< "$body"; echo $?)"

printf '%d passed, %d failed\n' "$pass" "$fail"
[[ $fail -eq 0 ]]
