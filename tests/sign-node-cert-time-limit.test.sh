#!/bin/bash
# The agent type of fog-sign-node-cert ends itself and its children (#4545).
#
# THE RISK. The server holds the lock of a host row while the helper runs, so
# a helper that hangs stops every other write of that row. A timeout around
# sudo does not end it: the limit is in the helper.
#
# Runs a working copy of the helper with a 2 second limit and an openssl that
# hangs. No root, no CA.
#
# Usage: bash tests/sign-node-cert-time-limit.test.sh
# Exit status 0 = pass or skip, 1 = fail.

REPO="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
HELPER="$REPO/packages/pki/fog-sign-node-cert"

[[ -f $HELPER ]] || { echo "ERROR: $HELPER not found" >&2; exit 1; }
command -v timeout >/dev/null 2>&1 || { echo "SKIP: timeout is not installed"; exit 0; }

WORK="$(mktemp -d)" || exit 1
trap 'rm -rf "$WORK"' EXIT

PASS=0
FAIL=0
ok()  { PASS=$((PASS + 1)); printf '  ok    %s\n' "$1"; }
bad() { FAIL=$((FAIL + 1)); printf '  FAIL  %s\n' "$1"; }

mkdir -p "$WORK/top/staging" "$WORK/bin"
chmod 0700 "$WORK/top"
id="deadbeefcafe4000900000000000000f"
echo csr > "$WORK/top/staging/$id.csr"
echo 7 > "$WORK/top/staging/$id.agent"
echo ca > "$WORK/ca.pem"
printf '%s\n' "PKI_STAGING=$WORK/top/staging" "PKI_AGENT_CA_CERT=$WORK/ca.pem" \
    "PKI_AGENT_CA_KEY=$WORK/ca.pem" > "$WORK/conf"
# The hang records its pid, so the test can see whether it ended.
printf '#!/bin/bash\necho $$ > %q\nexec sleep 30\n' "$WORK/pid" > "$WORK/bin/openssl"
chmod +x "$WORK/bin/openssl"

grep -q 'exec timeout -k 2 20 ' "$HELPER" \
    && ok "the shipped limit is 20 seconds" || bad "the shipped limit is 20 seconds"
# As node-cert-external-ca.test.sh: the config path and the root guard.
sed -e "s|^CONF=.*|CONF=\"$WORK/conf\"|" \
    -e '/^\[\[ \$EUID -eq 0 \]\]/d' \
    -e 's/exec timeout -k 2 20 /exec timeout -k 2 2 /' "$HELPER" > "$WORK/helper.sh"
chmod +x "$WORK/helper.sh"

start=$SECONDS
# Read through a pipe, as the server does: it ends only when every child has.
out="$(PATH="$WORK/bin:$PATH" "$WORK/helper.sh" agent "$id" 2>&1)"
status=$?
took=$((SECONDS - start))

[[ $status == 124 ]] && ok "exit 124" || bad "exit 124 (got $status: $out)"
((took < 10)) && ok "it ends at the limit" || bad "it ends at the limit (took ${took}s)"
if [[ -s $WORK/pid ]] && ! kill -0 "$(cat "$WORK/pid")" 2>/dev/null; then
    ok "the hung child ends too"
else
    bad "the hung child ends too"
fi
compgen -G "$WORK/top/.fog-sign-*" >/dev/null \
    && bad "the work directory is removed" || ok "the work directory is removed"

# timeout signals the helper, then its process group. The second signal can
# arrive during the cleanup (#4566): this rm sends it to the helper and itself.
real_rm="$(command -v rm)"
cat > "$WORK/bin/rm" <<EOF
#!/bin/bash
if [[ \$1 == -rf ]]; then
    echo again >> "$WORK/again"
    kill -TERM "\$PPID" \$\$
fi
exec "$real_rm" "\$@"
EOF
chmod +x "$WORK/bin/rm"
out="$(PATH="$WORK/bin:$PATH" "$WORK/helper.sh" agent "$id" 2>&1)"
status=$?
"$real_rm" -f "$WORK/bin/rm"
[[ $status == 124 && -s $WORK/again ]] && ok "a second signal arrives in the cleanup" \
    || bad "a second signal arrives in the cleanup (got $status: $out)"
compgen -G "$WORK/top/.fog-sign-*" >/dev/null \
    && bad "the work directory is removed after a second signal" \
    || ok "the work directory is removed after a second signal"

# A name that exists is not the helper's to use or to remove.
mkdir "$WORK/top/.fog-sign-taken"
echo keep > "$WORK/top/.fog-sign-taken/file"
printf '#!/bin/bash\necho %q\n' "$WORK/top/.fog-sign-taken" > "$WORK/bin/mktemp"
chmod +x "$WORK/bin/mktemp"
out="$(PATH="$WORK/bin:$PATH" "$WORK/helper.sh" agent "$id" 2>&1)"
status=$?
[[ $status == 1 && $out == *"could not create a working directory"* \
    && $(ls -A "$WORK/top/.fog-sign-taken") == file ]] \
    && ok "a directory that exists is refused and kept" \
    || bad "a directory that exists is refused and kept (got $status: $out)"

echo
echo "  $PASS passed, $FAIL failed"
((FAIL == 0))
