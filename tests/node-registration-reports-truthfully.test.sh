#!/bin/bash
#
# Guards GH-575 and GH-2529: a node<->master maintenance call that did not
# land must not report success, and must not print what came back.
#
#   tests/node-registration-reports-truthfully.test.sh
#
# registerStorageNode() and updateStorageNodeCredentials() used to POST to
# THIS node's own web tier at maintenance/create_update_node.php (GH-575: a
# filtering proxy, or a 308 to the schema page, answered in its place and
# curl exited 0 for all of it). GH-2529 made create_update_node.php a
# command-line script that the installer runs as the web user, so that class of
# failure is gone and what remains is the script's exit status and the one
# reason line it prints on stdout. This test pins what the installer does with
# both:
#
#   1. neither call lets the script's stdout reach the installer's own output,
#   2. neither call goes through curl or HTTP any more,
#   3. behavioral: a non-zero exit is reported as Failed and never as Done, a
#      refusal shows the script's reason, a failed registration skips the
#      credential step, and a clean exit is Done. Section 3 runs the real
#      function bodies out of functions.sh against a stub that stands in for
#      _runMaintenanceScript. Source assertions alone cannot tell "checks the
#      exit status" from "checks it wrongly".
#
# No root, no network, no FOG install.
#
# Exit status 0 = pass, 1 = fail.

cd "$(dirname "$0")/.." || exit 1
FUNCS="lib/common/functions.sh"
[[ -r $FUNCS ]] || { echo "cannot read $FUNCS -- run this from the repository"; exit 1; }

PASS=0
FAIL=0
ok()  { PASS=$((PASS + 1)); printf '  ok    %s\n' "$1"; }
bad() { FAIL=$((FAIL + 1)); printf '  FAIL  %s\n' "$1"; }

# body <function-name> -- one shell function's text, comments stripped. This
# file's own prose names curl; a gate its documentation satisfies is not a gate.
body() {
    awk -v fn="$1" '
        $0 ~ "^" fn "\\(\\) \\{" { inside = 1 }
        inside { print }
        inside && /^}/ { exit }
    ' "$FUNCS" | grep -vE '^[[:space:]]*#'
}

echo "1. neither call lets the script's stdout reach the installer's output"

for fn in registerStorageNode updateStorageNodeCredentials; do
    stray=0
    while IFS= read -r line; do
        [[ $line == *_runMaintenanceScript* ]] || continue
        # Captured by $( ). Anything else prints.
        [[ $line == *'=$(_runMaintenanceScript'* \
            || $line == *'=$(_maintenanceStdin='*' _runMaintenanceScript'* ]] && continue
        stray=1
        printf '        uncaptured: %s\n' "$(printf '%s' "$line" | sed 's/^ *//' | cut -c1-90)"
    done < <(body "$fn")
    if [[ $stray -eq 0 ]]; then
        ok "$fn captures the script's output instead of printing it"
    else
        bad "$fn writes the script's output to the installer's own output"
    fi
done

echo
echo "2. neither call goes through curl or the web server"

for fn in registerStorageNode updateStorageNodeCredentials chooseStorageGroup updateStorageNodeAddress; do
    if body "$fn" | grep -qE 'curl|WEB_url_proto'; then
        bad "$fn still reaches maintenance/ over HTTP"
    else
        ok "$fn runs the script, not an HTTP request"
    fi
done

echo
echo "3. behavioral -- each failure is reported as a failure"

tmp=$(mktemp -d) || exit 1
trap 'rm -rf "$tmp"' EXIT

# The functions under test, lifted verbatim out of functions.sh. dots() comes
# with them so the output shape is the installer's own.
{
    body dots
    body _reportNodeStepFailure
    body _nodeExistsReply
    body registerStorageNode
    body updateStorageNodeCredentials
} > "$tmp/under-test.sh"

# The script, as the installer sees it: its arguments are logged, and the mode
# file picks what it answers. The existence probe is a check_node_exists.php
# call whose stdout is never the literal "exists", so the registration branch
# is always the one taken.
cat > "$tmp/harness.sh" <<HARNESS
NET_fog_server_ip=10.0.0.5
WEB_root=/
webdirdest=/var/www/fog/
error_log=/dev/null
STORAGE_image_share_path=/images
snapindir=/opt/fog/snapins
PKI_client_cert_dir=/opt/fog/snapins/ssl
NET_interface=eth0
SVC_user=fogproject
SVC_password='hunter 2"x'
maxClients=10
_nodeRegistrationName() { echo "testnode"; }
_runMaintenanceScript() {
    printf '%s\n' "\$*" >> "$tmp/calls"
    printf 'STDIN=%s\n' "\${_maintenanceStdin-}" >> "$tmp/stdin"
    [[ \$1 == check_node_exists.php ]] && return 0
    case \$(cat "$tmp/mode") in
        refused)
            echo "refused: no storage group exists to put this node in"
            return 1
            ;;
        fatal)
            return 255
            ;;
        *)
            return 0
            ;;
    esac
}
. "$tmp/under-test.sh"
HARNESS

run_mode() {
    echo "$1" > "$tmp/mode"
    : > "$tmp/calls"
    : > "$tmp/stdin"
    bash -c ". '$tmp/harness.sh'; $2" 2>&1
}

for mode in refused fatal; do
    case $mode in
        refused) label="a refusal with a reason" ;;
        fatal)   label="a fatal exit with no output" ;;
    esac

    # Asserting on the registration line specifically: the existence probe
    # above it prints its own "Done", so a bare "no Done anywhere" test would
    # be red no matter what the registration did.
    out=$(run_mode "$mode" registerStorageNode)
    regline=$(printf '%s\n' "$out" | grep 'Node being registered')
    if [[ $regline == *Failed* && $regline != *Done* ]]; then
        ok "registerStorageNode reports Failed on $label"
    else
        bad "registerStorageNode did not report a failure on $label -- got: $(printf '%s' "$out" | tr '\n' '|' | cut -c1-140)"
    fi

    out=$(run_mode "$mode" updateStorageNodeCredentials)
    if [[ $out == *Failed* && $out != *Done* ]]; then
        ok "updateStorageNodeCredentials reports Failed on $label"
    else
        bad "updateStorageNodeCredentials did not report a failure on $label -- got: $(printf '%s' "$out" | tr '\n' '|' | cut -c1-140)"
    fi
done

# And the good path still says Done, or the assertions above are satisfied by
# a function that can only ever fail.
out=$(run_mode ok updateStorageNodeCredentials)
if [[ $out == *Done* && $out != *Failed* ]]; then
    ok "updateStorageNodeCredentials reports Done on exit 0"
else
    bad "updateStorageNodeCredentials does not report success on exit 0 -- got: $(printf '%s' "$out" | tr '\n' '|' | cut -c1-140)"
fi

out=$(run_mode ok registerStorageNode)
regline=$(printf '%s\n' "$out" | grep 'Node being registered')
if [[ $regline == *Done* && $regline != *Failed* ]]; then
    ok "registerStorageNode reports Done on exit 0"
else
    bad "registerStorageNode does not report success on exit 0 -- got: $(printf '%s' "$out" | tr '\n' '|' | cut -c1-140)"
fi

# The arguments are plain values (no base64). The password is NOT among them:
# it goes on stdin (--pass=-), quotes and spaces intact.
if grep -qF -- 'create_update_node.php newNode' "$tmp/calls" \
        && grep -qF -- '--ip=10.0.0.5' "$tmp/calls" \
        && grep -qF -- '--pass=-' "$tmp/calls" \
        && ! grep -qF -- 'hunter' "$tmp/calls" \
        && grep -qF -- '--name=testnode' "$tmp/calls"; then
    ok "newNode gets plain field values, and the password is not in them"
else
    bad "newNode arguments are wrong -- got: $(cat "$tmp/calls")"
fi
# 0 is no replication limit. 1 was 1 Kbps (#3443).
if grep -qE -- '--bandwidth=0( |$)' "$tmp/calls"; then
    ok "newNode registers the node with no replication limit"
else
    bad "newNode sets a replication limit -- got: $(cat "$tmp/calls")"
fi
if grep -qxF -- 'STDIN=hunter 2"x' "$tmp/stdin"; then
    ok "newNode hands the password to the script on stdin, intact"
else
    bad "newNode did not put the password on stdin -- got: $(cat "$tmp/stdin")"
fi
run_mode ok updateStorageNodeCredentials >/dev/null
if ! grep -qF -- 'hunter' "$tmp/calls" && grep -qxF -- 'STDIN=hunter 2"x' "$tmp/stdin"; then
    ok "nodePass keeps the password off the arguments and on stdin"
else
    bad "nodePass leaked the password into the arguments -- got: $(cat "$tmp/calls")"
fi

# #2523: a refusal shows the script's reason line, and the credential step
# that follows skips itself instead of printing a false "Done".
out=$(run_mode refused 'registerStorageNode; updateStorageNodeCredentials')
if [[ $out == *'The script said: refused: no storage group exists to put this node in'* ]]; then
    ok "a refused registration shows the script's reason"
else
    bad "a refused registration hides the script's reason -- got: $(printf '%s' "$out" | tr '\n' '|' | cut -c1-200)"
fi
if [[ $out != *'Ensuring node username and passwords match'* ]]; then
    ok "a failed registration skips the credential update"
else
    bad "the credential update ran after a failed registration -- got: $(printf '%s' "$out" | tr '\n' '|' | cut -c1-200)"
fi

echo
printf '%d passed, %d failed\n' "$PASS" "$FAIL"
[[ $FAIL -eq 0 ]]
