#!/bin/bash
#
# The pool read key (#3995, ADR 0070): the pair on the main server, its line in
# authorized_keys, how a node gets it, and what a real sshd lets it do.
#
#   tests/fog-pool-read-key.test.sh
#
# Runs the installer functions as the current user on a scratch home:
#   - the pair is made once, a second run changes no key and leaves one line;
#   - other lines of authorized_keys stay, a failed write loses none;
#   - a node takes the key only with its own signature: a changed key, a changed
#     signature and the two keys of the answer swapped change nothing;
#   - each failure is one warning and never an error status;
#   - the uninstaller removes the line and the script;
#   - with a real sshd the key starts fog-pool-read and nothing else. Each
#     refusal is also run with a key that has no limits, where it must work.
# sshd runs as "sshd -i" behind ProxyCommand, so there is no port and no daemon.
#
# No root, no network. Exit status 0 = pass or skip, 1 = fail.

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
REPO="$(cd "$HERE/.." && pwd)"
for t in ssh-keygen php jq openssl; do
    command -v $t >/dev/null 2>&1 || { echo "SKIP: no $t"; exit 0; }
done

PASS=0 FAIL=0
ok()  { PASS=$((PASS + 1)); printf '  ok    %s\n' "$1"; }
bad() { FAIL=$((FAIL + 1)); printf '  FAIL  %s\n' "$1"; }
is()  { [[ $1 == "$2" ]] && ok "$3" || bad "$3 (expected '$2', got '$1')"; }

WORK="$(mktemp -d)" || exit 1
trap '[[ -n ${SSH_AGENT_PID:-} ]] && kill "$SSH_AGENT_PID" 2>/dev/null; rm -rf "$WORK"' EXIT
sshdPath=$(PATH="$PATH:/usr/sbin:/usr/local/sbin:/sbin" command -v sshd)

# shellcheck source=/dev/null
. "$REPO/lib/common/functions.sh" >/dev/null 2>&1
# shellcheck source=/dev/null
. "$REPO/lib/common/uninstall.sh" >/dev/null 2>&1
# shellcheck source=/dev/null
. "$REPO/packages/pki/node-cert-request.sh" >/dev/null 2>&1
declare -F _setupPoolReadKey _installPoolReadKey _writePoolReadLine _removePoolRead >/dev/null \
    || { echo "ERROR: a function is missing" >&2; exit 1; }
error_log="$WORK/error.log"
: >"$error_log"
dots() { printf '%s' "$1..."; }
me="$(id -un)"
SVC_user="$me" apacheuser="$me" ipaddress=127.0.0.1
fogprogramdir="$WORK/opt fog"
home="$WORK/home"
auth="$home/.ssh/authorized_keys"
mkdir -p "$home" "$WORK/sshbin" "$fogprogramdir/bin"
# Not $home: the functions have a local of that name.
getent() { echo "$me:x:1000:1000::$WORK/home:/bin/sh"; }
# Both need root. Each call is written down.
_asSvc() { echo "asSvc $1 $2 $3 $4" >>"$WORK/calls"; "$@"; }
chown() { echo "chown $*" >>"$WORK/calls"; }
# An sshd that answers -T only.
cat >"$WORK/sshbin/sshd" <<STUB
#!/bin/bash
cat "$WORK/sshd-T" && [[ ! -e "$WORK/sshd-fails" ]]
STUB
chmod +x "$WORK/sshbin/sshd"
realPath="$PATH"
PATH="$WORK/sshbin:$PATH"
sshdOK() { printf 'pubkeyauthentication yes\nauthorizedkeysfile .ssh/authorized_keys\n' >"$WORK/sshd-T"; }
sshdOK
eval "$(declare -f _setupPoolReadKey | sed "s#/etc/fog/ssh#$WORK/keys#")"
key="$WORK/keys/fog_pool_read_key"
# run <function> [args]: sets out and rc. Each run is one run of the installer.
run() { out=$(poolReadWarned=""; "$@" 2>&1); rc=$?; }
warnings() { grep -c 'cannot read the state of the storage folders here' <<<"$out"; }
poolLines() { grep -c 'fog-pool-read' "$auth"; }

echo "the pair on the main server:"
mkdir -p "$home/.ssh"
printf '# mine\nssh-rsa AAAAother me@pc\nssh-ed25519 AAAAlast no-newline' >"$auth"
run _setupPoolReadKey
is "$rc $(warnings)" "0 0" "the first run succeeds"
pub=$(awk '{ print $1 " " $2 }' "$key.pub")
[[ $pub =~ ^ecdsa-sha2-nistp256\  ]] && ok "the key is ECDSA P-256" || bad "the key is '$pub'"
is "$(stat -c %a "$key") $(stat -c %a "$key.pub") $(stat -c %a "$WORK/keys")" "600 644 750" "the modes"
grep -qx "chown $me:$me $key" "$WORK/calls" && ok "the web user owns the private key" || bad "the owner of the private key"
grep -qx "chown root:$me $WORK/keys" "$WORK/calls" && ok "root owns the folder" || bad "the owner of the folder"
line="restrict,command=\"${WORK}/opt\\ fog/bin/fog-pool-read\" $pub fog-pool-read"
is "$(cat "$auth")" $'# mine\nssh-rsa AAAAother me@pc\nssh-ed25519 AAAAlast no-newline\n'"$line" "one line is added, the others stay"
grep -q '^asSvc /bin/sh' "$WORK/calls" && ok "the storage account writes the line" || bad "root writes the line"
before=$(sha256sum "$key" "$key.pub" "$auth"; stat -c %Y.%i "$auth")
chmod 640 "$key"
run _setupPoolReadKey
is "$(sha256sum "$key" "$key.pub" "$auth"; stat -c %Y.%i "$auth")" "$before" "a second run changes no key and no line"
is "$(stat -c %a "$key") $(poolLines)" "600 1" "and puts the mode back"
rm "$key.pub"
run _setupPoolReadKey
is "$(awk '{ print $1 " " $2 }' "$key.pub") $(poolLines)" "$pub 1" "a lost .pub is made again from the key"
! grep -rq 'PRIVATE KEY' "$error_log" "$WORK/calls" && ok "no private key in the log" || bad "a private key is in the log"

echo "the line:"
ssh-keygen -q -t ecdsa -b 256 -N '' -C x -f "$WORK/new" && new=$(awk '{ print $1 " " $2 }' "$WORK/new.pub")
printf '%s an open line of the same key\nrestrict,command="/old/bin/fog-pool-read" ecdsa-sha2-nistp256 AAAA x\n' "$new" >>"$auth"
run _authorizePoolReadKey "$new"
is "$(poolLines) $(grep -c "${new#* }" "$auth") $(wc -l <"$auth")" "1 1 4" "a new key takes the place of the old line, and of every line with that key"
echo 'ssh-ed25519 AAAA backup for fog-pool-read' >>"$auth"
run _authorizePoolReadKey "$new"
is "$(grep -c '^ssh-ed25519 AAAA backup for fog-pool-read$' "$auth") $(poolLines)" "1 2" "a line of an admin that only ends in our name stays"
good=$(cat "$auth")
for k in "" "$new x" "$new"$'\n'"ssh-rsa AAAA" "command=\"sh\" $new" "ssh-rsa AAAAB3" 'ecdsa-sha2-nistp256 AA"A' "ecdsa-sha2-nistp256  AAAA"; do
    run _authorizePoolReadKey "$k"
    is "$rc $(warnings) $(cat "$auth")" "0 1 $good" "$(printf '%.40q' "$k") is not written"
done
run eval 'fogprogramdir="/opt/a\"b"; _authorizePoolReadKey "$new"'
is "$(warnings) $(cat "$auth")" "1 $good" "a FOG folder with a quote in its name is not written"
# A full disk: the new file cannot be complete.
printf '#!/bin/sh\nexit 1\n' >"$WORK/sshbin/awk"; chmod +x "$WORK/sshbin/awk"
_asSvc() { "$@"; }
run _writePoolReadLine "$home" "restrict,command=\"/x/bin/fog-pool-read\" $pub fog-pool-read"
is "$rc $(cat "$auth")" "1 $good" "a write that fails costs no line"
rm "$WORK/sshbin/awk"
is "$(ls -A "$home/.ssh")" "authorized_keys" "and leaves no file"
( _authorizePoolReadKey "$new" & _authorizePoolReadKey "$new" & wait ) >/dev/null 2>&1
is "$(cat "$auth")" "$good" "two runs at the same time leave one line"

echo "sshd settings:"
says() { run _authorizePoolReadKey "$new"; [[ $rc -eq 0 && $(warnings) -eq 1 && $out == *"$1"* ]] && ok "$2" || bad "$2 (rc=$rc out='$out')"; }
quiet() { run _authorizePoolReadKey "$new"; is "$rc [$out]" "0 []" "$1"; }
printf 'pubkeyauthentication no\nauthorizedkeysfile .ssh/authorized_keys\n' >"$WORK/sshd-T"
says "does not allow a sign-in with a key" "key sign-in is off: one warning"
for f in none "/etc/ssh/keys/%u" ".ssh/authorized_keys2"; do
    printf 'pubkeyauthentication yes\nauthorizedkeysfile %s\n' "$f" >"$WORK/sshd-T"
    says "AuthorizedKeysFile" "AuthorizedKeysFile $f: one warning"
done
for f in ".ssh/authorized_keys .ssh/authorized_keys2" "%h/.ssh/authorized_keys" "$WORK/home/.ssh/authorized_keys"; do
    printf 'pubkeyauthentication yes\nauthorizedkeysfile %s\n' "$f" >"$WORK/sshd-T"
    quiet "AuthorizedKeysFile ${f#$WORK}: no warning"
done
good=$(cat "$auth")
sshdOK; echo 'forcecommand none' >>"$WORK/sshd-T"
quiet "no ForceCommand: no warning"
sshdOK; echo 'forcecommand internal-sftp' >>"$WORK/sshd-T"
says "ForceCommand" "a ForceCommand, which wins over the line: one warning"
without=$(grep -v '/bin/fog-pool-read"' <<<"$good")
is "$(cat "$auth")" "$without" "and the line goes"
_asSvc() { return 1; }
printf '%s\n' "$good" >"$auth"
says "is still in $auth" "a line that cannot go: the warning names the file"
_asSvc() { "$@"; }
for how in "rm $WORK/sshd-T" ": >$WORK/sshd-T" "touch $WORK/sshd-fails"; do
    sshdOK; printf '%s\n' "$good" >"$auth"
    eval "$how"
    says "settings of sshd could not be read" "sshd -T fails or is empty (${how%% *}): one warning"
    is "$(cat "$auth")" "$without" "and the line goes"
done
rm "$WORK/sshd-fails"
# Ubuntu with ssh.socket, before the first sign-in after a boot: no /run/sshd.
sshdOK; printf '%s\n' "$good" >"$auth"
cp "$WORK/sshbin/sshd" "$WORK/sshd-stub"
sshdRunDir="$WORK/run-sshd"
printf '#!/bin/bash\n[[ -d "%s" ]] || { echo "Missing privilege separation directory: %s"$'"'\\r'"' >&2; exit 255; }\ncat "%s"\n' \
    "$sshdRunDir" "$sshdRunDir" "$WORK/sshd-T" >"$WORK/sshbin/sshd"
quiet "the folder of ssh is missing: no warning"
is "$(cat "$auth") $(stat -c %a "$sshdRunDir")" "$good 755" "the line stays, and the folder is made"
unset sshdRunDir
mv "$WORK/sshd-stub" "$WORK/sshbin/sshd"
sshdOK
mv "$WORK/keys" "$WORK/keys.away"
ssh-keygen() { return 127; }
run _setupPoolReadKey
is "$rc $(warnings) $(ls -A "$WORK/keys")" "0 1 " "no ssh-keygen: one warning and no half-made key"
unset -f ssh-keygen
rm -rf "$WORK/keys"; mv "$WORK/keys.away" "$WORK/keys"

echo "a node asks the main server:"
FOG_install_type=S DB_host=10.0.0.1 DB_password='p&ss"w>rd$x' WEB_root=/fog/
pool="$new"
main=$(ssh-keygen -q -t rsa -b 2048 -N '' -C main -f "$WORK/main" && head -n 1 "$WORK/main.pub")
hmac() { php -r 'echo hash_hmac("sha256", $argv[1], $argv[2]);' -- "$1" "$DB_password"; }
# The main server: answers as nodesshkey.php does. $mode is the attack.
curl() {
    local a nonce="" k="$main" p="$pool" km pm
    for a in "$@"; do [[ $a == nonce=* ]] && nonce="${a#nonce=}"; done
    km=$(hmac "$nonce"$'\n'"$k") pm=$(hmac "poolkey"$'\n'"$nonce"$'\n'"$p")
    case $mode in
        old) jq -n --arg k "$k" --arg h "$km" '{key: $k, hmac: $h}'; return ;;
        403) echo '{"error":"no storage node is registered at 10.0.0.9"}'; return ;;
        key) p="${p/AAAA/AAAB}" ;;
        hmac) pm="${pm%?}$([[ ${pm: -1} == 0 ]] && echo 1 || echo 0)" ;;
        replay) pm=$(hmac "poolkey"$'\n'"00000000000000000000000000000000"$'\n'"$p") ;;
        swap) a="$k" k="$p" p="$a" a="$km" km="$pm" pm="$a" ;;
        # The signature of the first key, offered for the pool key, and back.
        asPool) p="$k" pm="$km" ;;
        asMain) k="$p" km="$pm" ;;
        options) p="command=\"sh\" $p" pm=$(hmac "poolkey"$'\n'"$nonce"$'\n'"$p") ;;
    esac
    jq -n --arg k "$k" --arg h "$km" --arg p "$p" --arg q "$pm" '{key: $k, hmac: $h, poolKey: $p, poolHmac: $q}'
}
mode=good
printf 'ssh-rsa AAAAother me@pc\n' >"$auth"
run _fetchFogSshKey
is "$rc $(warnings) $(cat "$auth")" "0 0 ssh-rsa AAAAother me@pc"$'\n'"$main"$'\n'"restrict,command=\"$WORK/opt\\ fog/bin/fog-pool-read\" $new fog-pool-read" \
    "a good answer adds both keys, each with its own line"
have=$(cat "$auth")
run _fetchFogSshKey
is "$(cat "$auth")" "$have" "a second run changes nothing"
# With nothing there yet, so that a refused key cannot hide behind a good line.
for mode in key hmac replay asPool options old; do
    printf '%s\n' "$main" >"$auth"
    run _fetchFogSshKey
    is "$rc $(warnings) $(cat "$auth")" "0 1 $main" "answer '$mode': one warning, and no pool line"
done
for mode in swap asMain; do
    : >"$auth"
    run _fetchFogSshKey
    is "$rc $(grep -v fog-pool-read "$auth")" "0 " "answer '$mode': no key gets a shell"
done
mode=403
printf '%s\n' "$have" >"$auth"
run _fetchFogSshKey
is "$rc $(warnings) $(cat "$auth")" "0 0 $have" "a refusal of the main server changes nothing, and gives its own reason only"
unset -f curl
# node_creds.php ended with status 3 to 5: the credentials came, the host keys did not go.
_nodeCertPhp() { echo "$WORK/php3"; }
_rootCodeScript() { echo x; }
printf '#!/bin/sh\nexit $(cat "%s/st")\n' "$WORK" >"$WORK/php3"; chmod +x "$WORK/php3"
for c in "3 were not stored there" "4 this node has no readable SSH host keys" "5 it is not ready for that. Update it"; do
    echo "${c%% *}" >"$WORK/st"; run _fetchNodeCreds
    [[ "$rc $(warnings)" == "0 1" && $out == *"${c#* }"* ]] && ok "status ${c%% *}: one warning, '${c#* }'" || bad "status $c (rc=$rc out='$out')"
done
echo 1 >"$WORK/st"; run _fetchNodeCreds
is "$rc $(warnings)" "1 0" "credentials that did not come: the installer says so, as before"
run eval 'echo 5 >"$WORK/st"; _fetchNodeCreds; _installPoolReadKey 00 "{}"'
is "$(warnings)" 1 "an old main server gives one warning, not two"
run eval 'echo 4 >"$WORK/st"; _fetchNodeCreds; _installPoolReadKey 00 "{\"poolKey\":\"x\",\"poolHmac\":\"y\"}"'
is "$(warnings)" 2 "two different reasons are both on the screen"

echo "the files of the repository:"
grep -q 'poolkey\\n' "$REPO/packages/web/service/nodesshkey.php" && ok "nodesshkey.php signs with the same first word" || bad "nodesshkey.php signs with another word"
! grep -rl 'fog_pool_read_key' "$REPO/packages/web" --include='*.php' | grep -v -e 'service/nodesshkey.php' -e '/src/Net/PoolReader.php$' >"$WORK/users" \
    && ok "no other PHP file names the key, FOGSSH neither" || bad "the key is named in $(cat "$WORK/users")"
[[ $(declare -f installUtilities | grep -c '^ *_installPoolReadScript;\?$') -eq 1 ]] && ok "installUtilities installs the script" || bad "installUtilities does not install the script"
workingdir="$REPO/bin"
: >"$WORK/calls"
install() { echo "install $*" >>"$WORK/calls"; cp "$REPO/bin/fog-pool-read.sh" "${*: -1}"; }
chmod 777 "$fogprogramdir/bin"
run _installPoolReadScript
is "$rc [$out] $(stat -c %a "$fogprogramdir/bin")" "0 [] 755" "only root can write the folder of the script"
is "$(cat "$WORK/calls")" "chown root:root $fogprogramdir/bin"$'\n'"install -o root -g root -m 0755 $workingdir/../bin/fog-pool-read.sh $fogprogramdir/bin/fog-pool-read" "root owns the folder and the script"
install() { return 1; }
run _installPoolReadScript
is "$rc $(warnings) $(ls "$fogprogramdir/bin")" "0 1 " "a script that cannot be installed: one warning, and none is left"
unset -f install
[[ $(grep -c '^ *_setupPoolReadKey$' "$REPO/bin/installfog.sh") -eq 1 ]] && ok "the main install makes the key" || bad "the main install does not make the key"

echo "uninstall:"
printf '%s\n' "$have" >"$auth"
touch "$fogprogramdir/bin/fog-pool-read"
is "$(_poolReadKeysFile)" "$auth" "the plan names the file"
_asSvc() { return 1; }
_removePoolRead
is "$? $poolReadLeft" "0 $auth" "a line that cannot go is no failure, and its file is named"
[[ ! -e $fogprogramdir/bin/fog-pool-read ]] && ok "the script goes all the same" || bad "the script is still there"
_asSvc() { "$@"; }
_removePoolRead
is "$?$poolReadLeft $(cat "$auth")" "0 ssh-rsa AAAAother me@pc"$'\n'"$main" "the line goes, and the others stay"
_removePoolRead
is "$?$poolReadLeft $(_poolReadKeysFile)" "0 " "a second time is no failure"

# --- A real sshd ----------------------------------------------------------------
echo "a real sshd:"
PATH="$realPath"
finish() { echo; echo "$PASS passed, $FAIL failed"; [[ $FAIL -eq 0 ]]; exit; }
if [[ -z $sshdPath || $EUID -eq 0 ]] || ! command -v ssh >/dev/null; then
    echo "  skip  no sshd or ssh here, or this is root"
    finish
fi
unset -f getent
D="$WORK/sshd"
mkdir "$D"
cp "$REPO/bin/fog-pool-read.sh" "$fogprogramdir/bin/fog-pool-read"
chmod 755 "$fogprogramdir/bin/fog-pool-read"
ssh-keygen -q -t ed25519 -N '' -f "$D/host"
ssh-keygen -q -t ecdsa -b 256 -N '' -f "$D/free"
cat >"$D/config" <<EOF
HostKey $D/host
AuthorizedKeysFile $D/keys
PidFile none
# The scratch folder is below /tmp, which everybody can write.
StrictModes no
PasswordAuthentication no
KbdInteractiveAuthentication no
AllowTcpForwarding yes
AllowAgentForwarding yes
PermitTTY yes
Subsystem sftp internal-sftp
LogLevel VERBOSE
EOF
printf '%s\n' "restrict,command=\"$WORK/opt\\ fog/bin/fog-pool-read\" $pub fog-pool-read" "$(cat "$D/free.pub")" >"$D/keys"
printf 'node %s\n' "$(cat "$D/host.pub")" >"$D/known"
opts=(-F none -o "ProxyCommand=$sshdPath -i -f $D/config -E $D/log" -o "UserKnownHostsFile=$D/known"
    -o GlobalKnownHostsFile=/dev/null -o StrictHostKeyChecking=yes -o IdentitiesOnly=yes -o IdentityAgent=none
    -o BatchMode=yes)
# as <key> <args>: ssh with that key. Sets out and rc.
as() { local k="$1"; shift; out=$(timeout 20 ssh "${opts[@]}" -i "$k" "$@" 2>&1 </dev/null); rc=$?; }
as "$D/free" node 'echo it-works'
if [[ $out != *it-works* ]]; then
    echo "  skip  this sshd does not run as a user: ${out:0:300}"
    finish
fi
out=$(printf '%s\n' "$home" /none | timeout 20 ssh "${opts[@]}" -i "$key" node 'pool-facts 1' 2>&1); rc=$?
is "$rc $(head -n 1 <<<"$out") $(tail -n 1 <<<"$out")" "0 fog-pool-read 1 end" "the key reads the facts of a folder"
grep -qx "1"$'\t'"realpath"$'\t'"$home" <<<"$out" && ok "with the values of the folder" || bad "the values are missing: $out"
# both <name> <text that shows it worked> <args>: refused with the pool key, and works with the free one.
both() {
    local name="$1" sign="$2"
    shift 2
    as "$key" "$@"
    [[ $rc -ne 0 && $out != *"$sign"* ]] && ok "$name is refused" || bad "$name is not refused (rc=$rc out='$out')"
    as "$D/free" "$@"
    [[ $out == *"$sign"* ]] && ok "  and works with a key that has no limits" || bad "  $name does not work with the free key either (rc=$rc out='$out')"
}
both "another command" "made-it" node 'echo made-it'
both "a command after the right one" "made-it" node 'pool-facts 1; echo made-it'
out=$(echo 'echo made-it' | timeout 20 ssh "${opts[@]}" -T -i "$key" node 2>&1); rc=$?
is "$rc $out" "1 " "a shell is refused"
out=$(echo 'echo made-it' | timeout 20 ssh "${opts[@]}" -T -i "$D/free" node 2>&1)
is "$out" "made-it" "  and works with a key that has no limits"
as "$key" -tt node 'pool-facts 1'
[[ $out == *"PTY allocation request failed"* ]] && ok "a terminal (-t) is refused" || bad "a terminal: rc=$rc out='$out'"
as "$D/free" -tt node 'tty'
[[ $out == *"/dev/"* ]] && ok "  and works with a key that has no limits" || bad "  no terminal with the free key either: '$out'"
echo secret >"$D/file"
copy() { # <scp option> <key>
    rm -f "$D/got"
    timeout 20 scp -q $1 "${opts[@]}" -i "$2" "node:$D/file" "$D/got" >/dev/null 2>&1 </dev/null
    [[ -e $D/got ]] && echo yes || echo no
}
is "$(copy -O "$key") $(copy -O "$D/free")" "no yes" "scp (its old protocol) is refused, and works with the free key"
is "$(copy -s "$key") $(copy -s "$D/free")" "no yes" "scp over sftp is refused, and works with the free key"
sftpGet() { rm -f "$D/got"; echo "get $D/file $D/got" | timeout 20 sftp -q "${opts[@]}" -i "$1" -b - node >/dev/null 2>&1; [[ -e $D/got ]] && echo yes || echo no; }
is "$(sftpGet "$key") $(sftpGet "$D/free")" "no yes" "sftp is refused, and works with the free key"
# -W opens the same channel as a connection through -L. Nothing listens on port 1.
as "$key" -W 127.0.0.1:1 node
[[ $out == *"administratively prohibited"* ]] && ok "a tunnel from here (-L, -W) is refused" || bad "-W: '$out'"
as "$D/free" -W 127.0.0.1:1 node
[[ $out != *"administratively prohibited"* && $out == *"connect failed"* ]] && ok "  and is tried with the free key" || bad "  -W with the free key: '$out'"
both "a tunnel from the node (-R)" "Allocated port" -o ExitOnForwardFailure=yes -R 0:127.0.0.1:1 node 'sleep 0.2'
eval "$(ssh-agent -s -a "$D/agent")" >/dev/null
agentLog() {
    : >"$D/log"
    timeout 20 ssh -o "IdentityAgent=$D/agent" "${opts[@]}" -A -v -i "$1" node "$2" 2>&1 </dev/null
}
sed -i 's/^LogLevel.*/LogLevel DEBUG1/' "$D/config"
agentLog "$key" 'pool-facts 1' >/dev/null
grep -qi 'agent forwarding disabled' "$D/log" && ok "the agent (-A) is refused" || bad "-A: $(grep -i agent "$D/log")"
[[ $(agentLog "$D/free" 'echo "sock=$SSH_AUTH_SOCK"') == *"sock=/"* ]] && ok "  and is passed on with the free key" || bad "  -A with the free key"
finish
