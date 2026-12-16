#!/bin/bash
#
# The node key is readable by the web user's group (#2988, ADR 0062).
#
#   tests/node-key-web-readable.test.sh
#
# A storage node's web server signs its web-path writes (boot arm, boot token,
# snapin start, task bind) with the node key, so the installer gives the key
# directory 0750 and the key 0640, group = the web user's primary group
# (_nodeKeyWebReadable in packages/pki/node-cert-request.sh). This test runs
# that function on a key in a temporary directory, with the current user as
# the web user, and checks the modes and the group. It also checks that
# _enrollNodeIdentity calls it on every run, before the enrollment request, so
# a key made by an older installer is fixed too.
#
# No root, no network. Exit status 0 = pass, 1 = fail.
cd "$(dirname "$0")/.." || exit 1
FUNCS="packages/pki/node-cert-request.sh"
[[ -r $FUNCS ]] || { echo "run this from the repository"; exit 1; }
PASS=0
FAIL=0
ok()  { PASS=$((PASS + 1)); printf '  ok    %s\n' "$1"; }
bad() { FAIL=$((FAIL + 1)); printf '  FAIL  %s\n' "$1"; }

# shellcheck source=/dev/null
source "$FUNCS"
declare -F _nodeKeyWebReadable >/dev/null || { echo "_nodeKeyWebReadable not found in $FUNCS"; exit 1; }

work=$(mktemp -d) || exit 1
trap 'rm -rf "$work"' EXIT
mkdir -m 0700 "$work/node"
key="$work/node/identity.key"
printf 'k' > "$key"
chmod 0600 "$key"

me=$(id -un)
grp=$(id -gn)
if _nodeKeyWebReadable "$key" "$me"; then ok "returns 0 for a known user"; else bad "returns 0 for a known user"; fi
[[ $(stat -c %a "$key") == 640 ]] && ok "the key is 0640" || bad "the key is 0640 (is $(stat -c %a "$key"))"
[[ $(stat -c %a "$work/node") == 750 ]] && ok "the key directory is 0750" || bad "the key directory is 0750 (is $(stat -c %a "$work/node"))"
[[ $(stat -c %G "$key") == "$grp" ]] && ok "the key group is the web user's group" || bad "the key group is the web user's group"
[[ $(stat -c %G "$work/node") == "$grp" ]] && ok "the directory group is the web user's group" || bad "the directory group is the web user's group"

# No web user, or one that does not exist: refuse, and change nothing.
chmod 0600 "$key"
if _nodeKeyWebReadable "$key" ""; then bad "refuses an empty web user"; else ok "refuses an empty web user"; fi
if _nodeKeyWebReadable "$key" "no-such-user-$$"; then bad "refuses an unknown web user"; else ok "refuses an unknown web user"; fi
[[ $(stat -c %a "$key") == 600 ]] && ok "a refusal leaves the key mode alone" || bad "a refusal leaves the key mode alone"

# The enrollment calls it on every run, before the request goes out.
body=$(declare -f _enrollNodeIdentity)
call=$(printf '%s\n' "$body" | grep -n '_nodeKeyWebReadable' | head -1 | cut -d: -f1)
post=$(printf '%s\n' "$body" | grep -n 'nodecert.php' | head -1 | cut -d: -f1)
if [[ -n $call && -n $post && $call -lt $post ]]; then
    ok "_enrollNodeIdentity sets the key group before the request"
else
    bad "_enrollNodeIdentity sets the key group before the request"
fi
if printf '%s\n' "$body" | grep -F '"${apacheuser:-}"' >/dev/null; then
    ok "_enrollNodeIdentity passes the installer's web user"
else
    bad "_enrollNodeIdentity passes the installer's web user"
fi

echo "node-key-web-readable: $PASS passed, $FAIL failed"
[[ $FAIL -eq 0 ]]
