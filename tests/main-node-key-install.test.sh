#!/bin/bash
#
# The installer gives the main server its own node key (#3128, ADR 0063 D15).
#
#   tests/main-node-key-install.test.sh
#
#   1. installfog.sh calls _enrollMainNodeKey once, on the main server branch,
#      right after updateStorageNodeCredentials;
#   2. the real function, with a fake php: it runs maintenance/main_node_key.php
#      of the copy that only root can change (#3930) with this server's address,
#      also with a remote database, prints the script's line, and on a failure
#      prints one line and returns 0;
#   3. a script that the web server user planted in the web folder never runs,
#      also when the copy is missing. A copy that this run did not install (-X
#      after a failed build) does not run either. The one line says so;
#   4. _enrollNodeIdentity and the web-readable key mode stay out of it.
#
# No root, no network, no FOG install.
#
# Exit status 0 = pass, 1 = fail.

cd "$(dirname "$0")/.." || exit 1
FUNCS="lib/common/functions.sh"
INST="bin/installfog.sh"
[[ -r $FUNCS && -r $INST ]] || { echo "cannot read $FUNCS or $INST"; exit 1; }

PASS=0
FAIL=0
ok()  { PASS=$((PASS + 1)); printf '  ok    %s\n' "$1"; }
bad() { FAIL=$((FAIL + 1)); printf '  FAIL  %s\n' "$1"; }

echo "1. the call in installfog.sh"

calls=$(grep -vE '^[[:space:]]*#' "$INST" | grep -c '_enrollMainNodeKey')
[[ $calls -eq 1 ]] && ok "one call" || bad "expected one call, found $calls"
# The storage node branch is the one that registers the node. The main server
# branch follows it.
node=$(grep -nE '^ +registerStorageNode$' "$INST" | tail -1 | cut -d: -f1)
creds=$(grep -nE '^ +updateStorageNodeCredentials$' "$INST" | tail -1 | cut -d: -f1)
call=$(grep -nE '^ +_enrollMainNodeKey$' "$INST" | tail -1 | cut -d: -f1)
main=$(grep -nE '^ +_ensureFosScriptsStore$' "$INST" | tail -1 | cut -d: -f1)
if [[ -n $node && -n $creds && -n $call && -n $main && $node -lt $creds && $creds -lt $call && $call -lt $main ]]; then
    ok "it is on the main server branch"
else
    bad "it is not on the main server branch (register $node, credentials $creds, call $call, scripts store $main)"
fi
next=$(sed -n "$((${creds:-0} + 1)),\$p" "$INST" | grep -vE '^[[:space:]]*(#|$)' | awk 'NR == 1 { print $1 }')
[[ $next == _enrollMainNodeKey ]] && ok "it is right after updateStorageNodeCredentials" \
    || bad "the step after updateStorageNodeCredentials is $next"

echo
echo "2. the function"

tmp=$(mktemp -d) || exit 1
trap 'rm -rf "$tmp"' EXIT
body() { awk -v name="$1" 'index($0, name "() {") == 1 { inside = 1 } inside { print } inside && /^}/ { inside = 0 }' "$FUNCS"; }
fn=$(body _enrollMainNodeKey)
[[ -n $fn ]] && ok "the function exists" || bad "the function is missing"
copy="$tmp/fog/lib/web/maintenance/main_node_key.php"
planted="$tmp/web/maintenance/main_node_key.php"
mkdir -p "$tmp/bin" "$(dirname "$copy")" "$(dirname "$planted")"
# The fake php runs the file it is given, as bash. So a file that must not run
# leaves a trace when it does.
cat > "$tmp/bin/php" <<EOF
#!/bin/bash
printf '%s\n' "\$@" > "$tmp/args"
for arg in "\$@"; do
    [[ -f \$arg ]] && . "\$arg"
done
exit "\$FAKE_STATUS"
EOF
chmod 0755 "$tmp/bin/php"
echo 'echo "$FAKE_LINE"' > "$copy"
echo "touch '$tmp/planted-ran'; echo planted" > "$planted"

# run <exit status> <line the script prints>
# installed: what installRootCode leaves in rootCodeInstalled.
installed=1
run() {
    rm -f "$tmp/args" "$tmp/err" "$tmp/planted-ran"
    PATH="$tmp/bin:$PATH" FAKE_STATUS="$1" FAKE_LINE="$2" bash -c "
        error_log='$tmp/err'
        webdirdest='$tmp/web/'
        fogprogramdir='$tmp/fog'
        NET_fog_server_ip=10.0.0.5
        DB_host=db.example.com
        rootCodeInstalled=$installed
        $(body _rootCodeDir)
        $(body _rootCodeScript)
        $fn
        _enrollMainNodeKey
        echo \"rc=\$?\"
    " 2>&1
}

out=$(run 0 "the script's line")
if [[ $out == " * the script's line"$'\n'"rc=0" ]]; then
    ok "it prints the script's line and returns 0"
else
    bad "on success it printed: $(printf '%s' "$out" | tr '\n' '|')"
fi
grep -qxF "$copy" "$tmp/args" 2>/dev/null \
    && ok "it runs main_node_key.php of the copy that only root can change, with a remote database too" \
    || bad "it did not run main_node_key.php of the copy: $(tr '\n' ' ' < "$tmp/args" 2>/dev/null)"
[[ ! -e $tmp/planted-ran ]] && ok "the script in the web folder does not run" \
    || bad "root ran the script of the web folder"
grep -qxF -- '--ip=10.0.0.5' "$tmp/args" 2>/dev/null \
    && ok "it passes this server's address" || bad "it did not pass --ip=10.0.0.5"

out=$(run 1 "refused: a reason")
if [[ $out == *"the signed file check of copied images does not work yet (refused: a reason)"* \
    && $out == *"rc=0" && $(printf '%s\n' "$out" | wc -l) -eq 2 ]]; then
    ok "a failure prints one line, and the install goes on"
else
    bad "on a failure it printed: $(printf '%s' "$out" | tr '\n' '|')"
fi
[[ $(cat "$tmp/err" 2>/dev/null) == *"refused: a reason"* ]] \
    && ok "the reason is in the error log" || bad "the reason is not in the error log"

echo
echo "3. the copy is missing, or is not of this run"

# not_run <case>
not_run() {
    out=$(run 0 "the script's line")
    [[ ! -e $tmp/planted-ran && ! -e $tmp/args ]] && ok "$1: no php starts, and the script in the web folder does not run" \
        || bad "$1: it ran: $(tr '\n' ' ' < "$tmp/args" 2>/dev/null)"
    if [[ $out == *"node key is not ready"*"$copy was not installed in this run. Run the installer again"* \
        && $out == *"rc=0" && $(printf '%s\n' "$out" | wc -l) -eq 2 ]]; then
        ok "...one line names the file and what to do, and the install goes on"
    else
        bad "$1: it printed: $(printf '%s' "$out" | tr '\n' '|')"
    fi
    [[ $(cat "$tmp/err" 2>/dev/null) == *"$copy was not installed in this run"* ]] \
        && ok "...the reason is in the error log" || bad "$1: the reason is not in the error log"
}
installed=""
not_run "an old copy"
installed=1
rm "$copy"
not_run "no copy"

echo
echo "4. the storage node path is not used"

if [[ -n $fn && $fn != *_nodeKeyWebReadable* && $fn != *_enrollNodeIdentity* && $fn != *curl* ]]; then
    ok "no web-readable key and no network request"
else
    bad "the function uses the storage node path, or is missing"
fi

echo
printf '%d passed, %d failed\n' "$PASS" "$FAIL"
[[ $FAIL -eq 0 ]]
