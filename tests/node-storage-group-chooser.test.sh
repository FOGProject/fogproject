#!/bin/bash
#
# Guards the storage-node installer's storage group question.
#
#   tests/node-storage-group-chooser.test.sh
#
# A new storage node used to join the master's lowest storage group with no
# question. chooseStorageGroup now reads the master's groups from
# create_update_node.php (listGroups) and, with more than one, asks which
# group the node joins. registerStorageNode sends the answer as
# storagegroupID. STORAGE_group_id in .fogsettings answers the question under
# -y and on a later run.
#
# Every way the list can be missing must leave today's behavior: no question,
# no error, and no storagegroupID, so the master uses its lowest group. That
# includes an endpoint older than listGroups, which answers it with an empty
# 200.
#
# A node the master already has is not asked (#2537): chooseStorageGroup asks
# check_node_exists.php first, and any reply but "exists" still asks.
#
# Section 0 reads installfog.sh. Section 1 runs _parseStorageGroupList on
# fixed replies. Section 2 runs the real function bodies out of functions.sh
# against a throwaway HTTP server that plays the endpoint, and asserts on what
# the installer printed and on what it posted.
#
# No root, no network beyond loopback, no FOG install.
#
# Exit status 0 = pass, 1 = fail.

cd "$(dirname "$0")/.." || exit 1
FUNCS="lib/common/functions.sh"
[[ -r $FUNCS ]] || { echo "cannot read $FUNCS -- run this from the repository"; exit 1; }

PASS=0
FAIL=0
ok()  { PASS=$((PASS + 1)); printf '  ok    %s\n' "$1"; }
bad() { FAIL=$((FAIL + 1)); printf '  FAIL  %s\n' "$1"; }

# body <function-name> -- one shell function's text, comments stripped.
body() {
    awk -v fn="$1" '
        $0 ~ "^" fn "\\(\\) \\{" { inside = 1 }
        inside { print }
        inside && /^}/ { exit }
    ' "$FUNCS" | grep -vE '^[[:space:]]*#'
}

tmp=$(mktemp -d) || exit 1
trap 'kill "$srvpid" 2>/dev/null; rm -rf "$tmp"' EXIT

{
    body dots
    body _reportNodePostFailure
    body _parseStorageGroupList
    body _nodeExistsReply
    body chooseStorageGroup
    body registerStorageNode
} > "$tmp/under-test.sh"

for fn in _parseStorageGroupList chooseStorageGroup; do
    if ! grep "^$fn() {" "$tmp/under-test.sh" >/dev/null; then
        bad "$fn() is not in $FUNCS"
        printf '\n%d passed, %d failed\n' "$PASS" "$FAIL"
        exit 1
    fi
done

b64() { printf '%s' "$1" | base64; }
TAB=$'\t'

echo "0. installfog.sh -- no upgrade flag gates the node steps (#2537)"

# bluseralreadyexists was set only to 0, so its two guards never skipped. The
# question is now gated on the master inside chooseStorageGroup, and the
# registration steps run on every run.
nocomment=$(grep -vE '^[[:space:]]*#' bin/installfog.sh)
grep 'bluseralreadyexists' <<< "$nocomment" >/dev/null \
    && bad "installfog.sh still reads bluseralreadyexists" \
    || ok "installfog.sh no longer has bluseralreadyexists"
grep -E '^[[:space:]]*chooseStorageGroup[[:space:]]*$' <<< "$nocomment" >/dev/null \
    && ok "installfog.sh calls chooseStorageGroup with no guard" \
    || bad "installfog.sh does not call chooseStorageGroup unguarded"
grep -E '^[[:space:]]*registerStorageNode[[:space:]]*$' <<< "$nocomment" >/dev/null \
    && ok "installfog.sh calls registerStorageNode with no guard" \
    || bad "installfog.sh does not call registerStorageNode unguarded"
echo

echo "1. _parseStorageGroupList"

parse() { bash -c ". '$tmp/under-test.sh'; _parseStorageGroupList \"\$1\"" _ "$1"; }

got=$(parse "5 $(b64 'second site')"$'\n'"3 $(b64 default)")
want="3${TAB}default"$'\n'"5${TAB}second site"
[[ $got == "$want" ]] && ok "two groups come back lowest id first, names decoded" \
    || bad "two groups -- got: $(printf '%q' "$got")"

got=$(parse "")
[[ -z $got ]] && ok "an empty reply (an older endpoint) is no list" \
    || bad "an empty reply gave: $(printf '%q' "$got")"

# The list line on a line of its own: markup around a well-formed line must
# still read as no list, not as group 3.
got=$(parse "<!doctype html><html>"$'\n'"3 $(b64 default)"$'\n'"</html>")
[[ -z $got ]] && ok "a reply carrying markup is no list" \
    || bad "markup gave: $(printf '%q' "$got")"

got=$(parse "abc $(b64 x)"$'\n'"0 $(b64 zero)"$'\n'"-4 $(b64 neg)"$'\n'"7 $(b64 seven)")
[[ $got == "7${TAB}seven" ]] && ok "a line whose id is not a positive number is skipped" \
    || bad "bad ids -- got: $(printf '%q' "$got")"

got=$(parse "4 $(b64 $'evil\e[31m\nname\tx')")
[[ $got == "4${TAB}evil[31mnamex" ]] \
    && ok "control characters are dropped from a name" \
    || bad "control characters -- got: $(printf '%q' "$got")"

got=$(parse "3 $(b64 a)"$'\n'"3 $(b64 b)")
[[ $(wc -l <<< "$got") -eq 1 ]] && ok "a repeated id is listed once" \
    || bad "a repeated id -- got: $(printf '%q' "$got")"

echo
echo "2. behavioral -- chooseStorageGroup and registerStorageNode"

if ! command -v python3 >/dev/null 2>&1 || ! command -v curl >/dev/null 2>&1; then
    echo "  SKIP  needs python3 and curl to stand up a local endpoint"
    printf '\n%d passed, %d failed\n' "$PASS" "$FAIL"
    [[ $FAIL -eq 0 ]]
    exit
fi

# The mode file picks what listGroups answers; every POST body is appended to
# the posts file, so the test can see what registration sent.
cat > "$tmp/srv.py" <<'PY'
import base64, sys
from http.server import BaseHTTPRequestHandler, HTTPServer
MODE, POSTS, PORTFILE = sys.argv[1], sys.argv[2], sys.argv[3]
def b(s): return base64.b64encode(s.encode()).decode()
class H(BaseHTTPRequestHandler):
    def reply(self, code, body=b''):
        self.send_response(code); self.send_header('Content-Length', str(len(body))); self.end_headers()
        self.wfile.write(body)
    def do_POST(self):
        data = self.rfile.read(int(self.headers.get('Content-Length', 0))).decode()
        with open(POSTS, 'a') as f:
            f.write(self.path + ' ' + data + '\n')
        mode = open(MODE).read().strip()
        if self.path.endswith('check_node_exists.php'):
            # 'registered': the master has this node. 'probeerror': the
            # probe gets no usable answer; the group list still works.
            if mode == 'registered':
                return self.reply(200, b'exists')
            if mode == 'probeerror':
                return self.reply(500, b'')
            return self.reply(200, b'')
        if 'listGroups' in data.split('&'):
            if mode in ('two', 'registered', 'probeerror'):
                return self.reply(200, ('5 %s\n3 %s' % (b('second'), b('default'))).encode())
            if mode == 'one':
                return self.reply(200, ('4 %s' % b('only')).encode())
            if mode == 'markup':
                return self.reply(200, ('<html>\n5 %s\n3 %s\n</html>' % (b('second'), b('default'))).encode())
            if mode == 'error':
                return self.reply(500, b'')
            # 'old': create_update_node.php before listGroups falls through
            # every branch and answers an empty 200.
            return self.reply(200)
        return self.reply(200)
    def log_message(self, *a): pass
s = HTTPServer(('127.0.0.1', 0), H)
open(PORTFILE, 'w').write(str(s.server_address[1]))
s.serve_forever()
PY

echo two > "$tmp/mode"
: > "$tmp/posts"
python3 "$tmp/srv.py" "$tmp/mode" "$tmp/posts" "$tmp/port" &
srvpid=$!
for _ in $(seq 1 50); do
    [[ -s $tmp/port ]] && break
    sleep 0.1
done
port=$(cat "$tmp/port" 2>/dev/null)
if [[ -z $port ]]; then
    bad "the stand-in endpoint did not start"
    printf '\n%d passed, %d failed\n' "$PASS" "$FAIL"
    exit 1
fi

cat > "$tmp/harness.sh" <<HARNESS
WEB_url_proto=http
NET_fog_server_ip=127.0.0.1:$port
WEB_root=/
STORAGE_image_share_path=/images
snapindir=/opt/fog/snapins
PKI_client_cert_dir=/opt/fog/snapins/ssl
NET_interface=eth0
SVC_user=fogproject
SVC_password=hunter2
maxClients=10
error_log=$tmp/error.log
_nodeRegistrationName() { echo "testnode"; }
. "$tmp/under-test.sh"
HARNESS

# run <mode> <stdin> <shell> -- runs the shell with the harness loaded, and
# prints the output followed by "|GROUP=<nodeGroupID>|KEY=<STORAGE_group_id>".
run() {
    echo "$1" > "$tmp/mode"
    : > "$tmp/posts"
    printf '%s' "$2" | bash -c ". '$tmp/harness.sh'; $3; echo \"|GROUP=\${nodeGroupID}|KEY=\${STORAGE_group_id}\"" 2>&1
}
asked() { [[ $1 == *'Which storage group'* ]]; }
regpost() { grep 'create_update_node.php .*newNode' "$tmp/posts"; }

# Two groups, interactive, Enter: the lowest group, asked once, and saved.
out=$(run two $'\n' 'chooseStorageGroup')
asked "$out" && ok "two groups: the question is asked" || bad "two groups: no question -- got: $out"
[[ $out == *'[3]'* ]] && ok "two groups: the default is the lowest group (3)" || bad "two groups: wrong default -- got: $out"
[[ $out == *'3) default'* && $out == *'5) second'* ]] && ok "two groups: both are listed by id and name" \
    || bad "two groups: the list is wrong -- got: $out"
[[ $out == *'|GROUP=3|KEY=3' ]] && ok "two groups, Enter: group 3 is chosen and saved" \
    || bad "two groups, Enter: got: $out"

# Two groups, an invalid answer, then 5.
out=$(run two $'9\n5\n' 'chooseStorageGroup')
[[ $out == *'Enter one of the ids'* && $out == *'|GROUP=5|KEY=5' ]] \
    && ok "two groups: an id not listed is asked again, then 5 is chosen and saved" \
    || bad "two groups, 9 then 5: got: $out"

# Two groups, no input at all: the default, no loop.
out=$(run two '' 'chooseStorageGroup')
[[ $out == *'|GROUP=3|KEY=3' ]] && ok "two groups, end of input: the default, no loop" \
    || bad "two groups, end of input: got: $out"

# Two groups under -y with no saved answer: today's behavior.
out=$(run two '' 'autoaccept=yes; chooseStorageGroup')
! asked "$out" && [[ $out == *'|GROUP=|KEY=' ]] \
    && ok "-y with no STORAGE_group_id: no question, no group sent (the lowest)" \
    || bad "-y, unset: got: $out"

# A saved answer the master has: used, no question.
out=$(run two '' 'autoaccept=yes; STORAGE_group_id=5; chooseStorageGroup')
! asked "$out" && [[ $out == *'|GROUP=5|KEY=5' ]] \
    && ok "STORAGE_group_id=5: group 5, no question" \
    || bad "STORAGE_group_id=5: got: $out"

# A saved answer the master does not have: one warning, the lowest group.
for bogus in 7 abc; do
    out=$(run two '' "STORAGE_group_id=$bogus; chooseStorageGroup")
    warns=$(grep -c 'Warning' <<< "$out")
    ! asked "$out" && [[ $warns -eq 1 && $out == *'lowest group, 3'* && $out == *"|GROUP=|KEY=$bogus" ]] \
        && ok "STORAGE_group_id=$bogus (not on the master): one warning, the lowest group, no question" \
        || bad "STORAGE_group_id=$bogus: got: $out"
done

# One group: nothing to ask.
out=$(run one '' 'chooseStorageGroup')
! asked "$out" && [[ $out == *'|GROUP=|KEY=' ]] && ok "one group: no question" \
    || bad "one group: got: $out"

# No list: an older endpoint, markup, an error status. No question, no error.
for mode in old markup error; do
    out=$(run "$mode" $'5\n' 'chooseStorageGroup')
    if ! asked "$out" && [[ $out == '|GROUP=|KEY=' ]]; then
        ok "no list ($mode): no question, no output, no group"
    else
        bad "no list ($mode): got: $out"
    fi
done

# #2537: a node the master already has is not asked, on any run. Two groups
# would ask; the probe's "exists" is what stops it.
out=$(run registered $'5\n' 'chooseStorageGroup')
! asked "$out" && [[ $out == '|GROUP=|KEY=' ]] \
    && ok "a node the master already has: no question, no group" \
    || bad "registered node: got: $out"
grep 'check_node_exists.php' "$tmp/posts" >/dev/null \
    && ok "the master is asked with check_node_exists.php" \
    || bad "registered node: check_node_exists.php was not asked -- posts: $(tr '\n' '|' < "$tmp/posts")"
grep 'listGroups' "$tmp/posts" >/dev/null \
    && bad "registered node: the group list was still fetched" \
    || ok "a node the master already has: the group list is not fetched"

# A saved answer still skips the question for a registered node.
out=$(run registered '' 'STORAGE_group_id=5; chooseStorageGroup')
! asked "$out" && [[ $out == '|GROUP=|KEY=5' ]] \
    && ok "registered node with STORAGE_group_id=5: no question, the saved key kept" \
    || bad "registered node, STORAGE_group_id=5: got: $out"

# The probe gets no answer: ask anyway. The answer only takes effect at
# registration, so asking is the safe side.
out=$(run probeerror $'5\n' 'chooseStorageGroup')
asked "$out" && [[ $out == *'|GROUP=5|KEY=5' ]] \
    && ok "the probe fails: the question is still asked, and 5 is chosen" \
    || bad "probe failure: got: $out"

# Registration carries the chosen group, base64 like every other field.
run two $'5\n' 'chooseStorageGroup; registerStorageNode' >/dev/null
reg=$(regpost)
[[ $reg == *"storagegroupID=$(b64 5)"* ]] && ok "registration sends storagegroupID for the chosen group" \
    || bad "registration did not send storagegroupID=$(b64 5) -- got: $reg"

# And sends none when no group was chosen, as before.
run old '' 'chooseStorageGroup; registerStorageNode' >/dev/null
reg=$(regpost)
[[ -n $reg && $reg != *storagegroupID* ]] && ok "with no list, registration sends no storagegroupID" \
    || bad "with no list, registration -- got: $reg"

echo
printf '%d passed, %d failed\n' "$PASS" "$FAIL"
[[ $FAIL -eq 0 ]]
