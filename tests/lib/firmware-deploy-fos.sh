#!/bin/bash
# Drive the FOS check-in loop and report transport against the test HTTP server.
set -e
overlay="$FOG_TEST_FOS_TREE/Buildroot/board/FOG/FOS/rootfs_overlay"
stage=$(mktemp -d) || exit 1
trap 'rm -rf -- "$stage"' EXIT
lib="$overlay/usr/share/fog/lib"
sed -e "s#/tmp/#$stage/#g" -e "s#/usr/share/fog/lib/#$lib/#g" "$lib/funcs.sh" > "$stage/funcs.sh"
sed -n '/^checkin() {$/,/^}$/p' "$overlay/bin/fog.checkin" > "$stage/checkin.sh"
printf '#!/bin/bash\nexec curl --max-time 120 "$@"\n' > "$stage/fog.curl"
chmod +x "$stage/fog.curl"
export PATH="$stage:$PATH"
. "$stage/funcs.sh"
. "$stage/checkin.sh"
printf "export fogreporttoken='%s'\n" "$FOG_TEST_REPORT_TOKEN" > "$stage/fogreport.vars"
web="$FOG_TEST_HTTP/"
mac="$FOG_TEST_MAC"
dots() { :; }
debugPause() { :; }
handleError() { printf '%s\n' "$1"; exit 3; }
usleep() { printf 'Unexpected check-in response (%s): %s\n' "$serverStatus" "${serverReason:-$serverBody}"; exit 4; }
firmwareScan() { fwScan=$FOG_TEST_SCAN; }

# The native FOS check-in loop handles unsuccessful shell commands itself.
set +e
fwVerifyPhase=prepare
post="mac=$mac&type=down"
checkin "$post&firmware_verification=prepare$(reportTokenField)" "$FOG_TEST_CHECKIN"
[[ $fwVerifyRequired == 1 ]] || handleError 'Core did not prepare the attempt'
if [[ ${FOG_TEST_PREPARE_ONLY:-0} == 1 ]]; then
    exit 0
fi
if ! firmwareVerificationPost; then
    [[ $serverStatus == 409 ]] || handleError "Final report: $serverReason"
    printf 'OBSERVATION CONFLICT\n'
fi
fwVerifyPhase=admit
checkin "$post&firmware_verification=admit$(reportTokenField)" "$FOG_TEST_CHECKIN"
printf 'ADMITTED\n'
