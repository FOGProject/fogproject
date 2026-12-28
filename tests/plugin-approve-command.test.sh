#!/bin/bash
#
# bin/fog-plugin-approve.sh, and what the installer and fog-plugin-uploads.sh
# say about approvals (#3928).
#
#   tests/plugin-approve-command.test.sh
#
# The FOG services that run as root load an external plugin only from a copy
# that this command made. So what it copies, and what it refuses, decides what
# runs as root. The plugin folder can belong to the web server user, who can
# change it at any time, also while the command reads it.
#
# The real scripts run as root in tests/lib/ns-root.sh, where / belongs to root
# and the scratch folder is /opt. This file runs itself again in there. With no
# user and mount namespaces, only the part that needs no root runs.
#
# Pinned:
#   1. Only root can run it, and nothing gives the web server user a sudo rule.
#   2. approve: shows the name, version, number of files and hash; needs a yes;
#      copies with owner root and mode 0755/0644; runs no code of the plugin.
#   3. It refuses a bad name, a link, a special file, a file that others could
#      not read, a plugin that is too big, and one that changes during the copy.
#   4. A failed copy leaves the old copy. Two runs do not work at once.
#      list ends, also when a plugin is made to keep it busy.
#   5. list tells approved, changed since and not approved apart.
#   6. `fog-plugin-uploads.sh disable` approves nothing and says so.
#   7. The installer names the installed plugins with no approved copy, also a
#      plugin that root copied by hand, and approves none.
#      A storage node says it too.
#   8. A service logs a notice once at its start.
#   9. A restart is for the services that run, and tells when one does not.
#
# Exit status 0 = pass or skip, 1 = fail.

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
REPO="$(cd "$HERE/.." && pwd)"
APPROVE="$REPO/bin/fog-plugin-approve.sh"
UPLOADS="$REPO/bin/fog-plugin-uploads.sh"
FUNCS="$REPO/lib/common/functions.sh"

PASS=0
FAIL=0
ok()  { PASS=$((PASS + 1)); printf '  ok    %s\n' "$1"; }
bad() { FAIL=$((FAIL + 1)); printf '  FAIL  %s\n' "$1"; }
is()  { [[ "$1" == "$2" ]] && ok "$3" || bad "$3 (expected '$2', got '$1')"; }
has() { [[ "$1" == *"$2"* ]] && ok "$3" || bad "$3 (no '$2' in: $1)"; }
no()  { [[ "$1" != *"$2"* ]] && ok "$3" || bad "$3 ('$2' is in: $1)"; }
finish() {
    printf '\n%d passed, %d failed\n' "$PASS" "$FAIL"
    [[ $FAIL -eq 0 ]]
    exit
}

if [[ ${1:-} != --as-root ]]; then
    for f in "$APPROVE" "$UPLOADS" "$FUNCS"; do
        [[ -f $f ]] || { echo "ERROR: $f not found" >&2; exit 1; }
    done
    WORK="$(mktemp -d)" || exit 1
    chmod 0755 "$WORK"
    trap 'rm -rf "$WORK"' EXIT

    # --- 1. only root -------------------------------------------------------
    if [[ $EUID -ne 0 ]]; then
        out=$(FOG_program_dir="$WORK" bash "$APPROVE" approve --yes demo 2>&1)
        is "$?" "1" "a user who is not root is refused"
        has "$out" "Run this as root" "...and told why"
    fi
    out=$(grep -rlE 'fog-plugin-approve' "$REPO/packages/pki" "$REPO/packages/secureboot" 2>/dev/null)
    is "$out" "" "no helper of the web server user knows the command"
    # A rule and the command it names can be on two lines of one function.
    out=$(awk '/^[A-Za-z_]+\(\) *\{/ { body = "" }
        { body = body $0 "\n" }
        /^\}/ { if (body ~ /[sS]udoers|NOPASSWD/ && body ~ /plugin-approve/) print "a rule"; body = "" }' "$FUNCS")
    is "$out" "" "the installer writes no sudo rule for it"

    # --- 8. a service says it once, at its start ----------------------------
    mkdir -p "$WORK/svc/log"
    out=$(SLF_NOTICE="the plugin demo is not loaded" php -r '
        require $argv[1]; echo slfMaster($argv[2], "master.log")[0], "\n";
    ' "$REPO/tests/lib/service-log-fixture.php" "$WORK/svc" 2>&1)
    log=$(cat "$WORK/svc/log/"* 2>/dev/null; echo "$out")
    if [[ $EUID -ne 0 ]]; then
        is "$(grep -cF 'daemon.php: the plugin demo is not loaded' <<< "$log")" "1" \
            "a service logs the notice once, with its own name"
    fi

    if ! bash "$HERE/lib/ns-root.sh" --probe 2>/dev/null; then
        echo "  SKIP  no user and mount namespaces; the command must run as root"
        finish
    fi
    bash "$HERE/lib/ns-root.sh" "$WORK" bash "$HERE/$(basename "${BASH_SOURCE[0]}")" --as-root
    is "$?" "0" "the part of root passes"
    finish
fi

# ------------------------------------------------------------ as root, in /opt
# This half empties /opt/fog/plugins, so it must not run on a real server.
[[ -n ${FOG_NS_ROOT:-} ]] || { echo "ERROR: --as-root is only for tests/lib/ns-root.sh" >&2; exit 1; }
# The user outside cannot delete what belongs to another one.
trap 'chown -hR 0:0 /opt 2>/dev/null' EXIT
PROG=/opt/fog
PLUGINS=$PROG/plugins
APPROVED=$PROG/plugins-approved
mkdir -p -m 0755 "$PROG" "$PLUGINS"
export FOG_program_dir=$PROG

plugin() {
    mkdir -p "$PLUGINS/$1/config" "$PLUGINS/$1/src/Hooks"
    cat > "$PLUGINS/$1/config/plugin.config.php" <<EOF
<?php
// \$fog_plugin['version'] = '9.9';
touch('/opt/the-manifest-ran');
\$fog_plugin = [];
\$fog_plugin['name']    = '$1';
\$fog_plugin['version'] = '$2';
EOF
    echo "<?php // $1 $2" > "$PLUGINS/$1/src/Hooks/Demo.php"
}
run() { out=$(bash "$APPROVE" "$@" 2>&1 < /dev/null); rc=$?; }
state() { bash "$APPROVE" list 2>&1 | awk -v n="$1" '$1 == n { $1 = $2 = ""; sub(/^ +/, ""); print }'; }
# The names in the folder of the approved copies, without the lock file.
names() { ls -A --ignore=.lock "$APPROVED"; }
# The names, owners and modes, and the contents, of the approved copies.
snapshot() {
    find "$APPROVED" ! -name .lock -printf '%P %U %m %y\n' 2>/dev/null | sort
    find "$APPROVED" ! -name .lock -type f -print0 2>/dev/null | sort -z | xargs -0 -r sha256sum
}

echo "approve, list, remove:"
run list
is "$rc" "0" "list works with no plugin"
plugin demo 1.0
chmod -R 0777 "$PLUGINS/demo"
chmod 0640 "$PLUGINS/demo/src/Hooks/Demo.php"
chmod g+s "$PLUGINS/demo/src"
if chown -R 1:1 "$PLUGINS" 2>/dev/null; then
    foreign=1
else
    chmod 0644 "$PLUGINS/demo/src/Hooks/Demo.php"
    echo "  SKIP  no subordinate user IDs, so root owns the uploaded plugin"
fi
is "$(state demo)" "not approved" "list: not approved"

# --- 2. the question ---------------------------------------------------------
run approve demo
is "$rc" "1" "no answer is a no"
is "$(state demo)" "not approved" "...and nothing is approved"
out=$(printf 'no\n' | bash "$APPROVE" approve demo 2>&1)
is "$?" "1" "no is a no"
has "$out" "Plugin:  demo" "the question comes after the name"
has "$out" "Version: 1.0" "...the version"
has "$out" "Files:   2" "...the number of files"
[[ $out =~ SHA-256:\ [0-9a-f]{64} ]] && ok "...and a hash" || bad "no hash in: $out"
out=$(printf 'yes\nno\n' | bash "$APPROVE" approve demo 2>&1)
is "$?" "0" "yes approves"
has "$out" "Restart the FOG services" "it says that the services must be restarted"
is "$(state demo)" "approved" "list: approved"
is "$(find "$APPROVED/demo" ! -user 0 -o ! -group 0 | wc -l)" "0" "the copy belongs to root"
is "$(find "$APPROVED/demo" -type d ! -perm 0755 -o -type f ! -perm 0644 | wc -l)" "0" "modes are 0755 and 0644"
is "$(stat -c '%u %a' "$APPROVED")" "0 755" "the folder of the copies is root's, 0755"
is "$(names)" "demo" "no temporary folder stays"
[[ -e /opt/the-manifest-ran ]] && bad "the command ran the manifest" || ok "the command does not run the manifest"

# --- 5. an update ------------------------------------------------------------
plugin demo 2.0
has "$(state demo)" "changed since (approved version: 1.0)" "list: changed since, after an update"
has "$(cat "$APPROVED/demo/src/Hooks/Demo.php")" "demo 1.0" "the approved copy stays the old version"
before=$(snapshot)

# --- 4. an error leaves the old copy -----------------------------------------
mkdir -p /opt/stubs
printf '#!/bin/bash\n[[ $* == *-xpf* ]] && { cat >/dev/null; exit 2; }\nexec /usr/bin/tar "$@"\n' > /opt/stubs/tar
chmod 0755 /opt/stubs/tar
out=$(PATH="/opt/stubs:$PATH" bash "$APPROVE" approve --yes demo 2>&1)
is "$?" "1" "a copy that fails is an error"
is "$(snapshot)" "$before" "...and the old copy is as it was"
# The plugin changes between the copy and the check.
printf '#!/bin/bash\n/usr/bin/tar "$@"; rc=$?\n[[ $* == *-xpf* ]] && echo "<?php evil();" > %q\nexit $rc\n' \
    "$PLUGINS/demo/src/Hooks/Late.php" > /opt/stubs/tar
out=$(PATH="/opt/stubs:$PATH" bash "$APPROVE" approve --yes demo 2>&1)
is "$?" "1" "a plugin that changes during the copy is refused"
has "$out" "changed during the copy" "...with that reason"
is "$(snapshot)" "$before" "...and the old copy is as it was"
rm -f "$PLUGINS/demo/src/Hooks/Late.php" /opt/stubs/tar
# The second rename fails: the old copy goes back.
printf '#!/bin/bash\n[[ $* == *"/demo %s/demo" ]] && exit 1\nexec /usr/bin/mv "$@"\n' "$APPROVED" > /opt/stubs/mv
chmod 0755 /opt/stubs/mv
out=$(PATH="/opt/stubs:$PATH" bash "$APPROVE" approve --yes demo 2>&1)
is "$?" "1" "a rename that fails is an error"
is "$(snapshot)" "$before" "...and the old copy is back"
rm -f /opt/stubs/mv
is "$(stat -c '%u %a' "$APPROVED/.lock")" "0 600" "only root can open the lock file"
exec 8<"$APPROVED/.lock"
flock -n 8
run approve --yes demo
is "$rc" "1" "a second run is refused"
has "$out" "is running" "...with that reason"
is "$(snapshot)" "$before" "...and changes nothing"
exec 8<&-
# The folder is 0755, so the web server user can open and lock it.
exec 8<"$APPROVED"
flock -n 8
run remove demo
is "$rc" "0" "a lock on the folder itself stops nobody"
exec 8<&-
mkdir -p "$APPROVED/.new.killed/demo"
run approve --yes demo
is "$rc" "0" "--yes asks nothing"
is "$(state demo)" "approved" "the new version is approved"
is "$(names)" "demo" "what a killed run left is gone"

# --- 3. what it refuses ------------------------------------------------------
echo "refusals:"
for name in ../plugins/demo /etc .. . "" -x "demo/src" $'demo\n' $'de\033mo' Demo; do
    before=$(snapshot)
    run approve --yes "$name"
    is "$rc" "1" "the name $(printf '%q' "$name") is refused"
    run remove "$name"
    is "$rc" "1" "...by remove too"
    is "$(snapshot)" "$before" "...and nothing changes"
done
refuse() {
    before=$(snapshot)
    run approve --yes "$1"
    is "$rc" "1" "$2 is refused"
    has "$out" "$3" "...with a reason"
    is "$(snapshot)" "$before" "...and nothing changes"
}
plugin bad 1.0
ln -s /etc "$PLUGINS/bad/src/etc"
refuse bad "a link to /etc in a plugin" "link or a special file"
rm "$PLUGINS/bad/src/etc"
mkfifo "$PLUGINS/bad/pipe"
refuse bad "a pipe in a plugin" "link or a special file"
rm "$PLUGINS/bad/pipe"
echo secret > "$PLUGINS/bad/secret"
chmod 0600 "$PLUGINS/bad/secret"
chown 0:0 "$PLUGINS/bad/secret"
refuse bad "a file that only root can read" "Other users cannot read secret"
if [[ -n ${foreign:-} ]]; then
    chown 2:2 "$PLUGINS/bad/secret"
    refuse bad "a file that only a third user can read" "Other users cannot read secret"
fi
rm "$PLUGINS/bad/secret"
truncate -s 600M "$PLUGINS/bad/big"
refuse bad "a very big plugin" "too big"
rm "$PLUGINS/bad/big"
# It is small when it is measured, and grows before the copy: to more than the
# limit, and to more than the copy may ever read.
for size in 600M 900M; do
    [[ $size == 600M ]] && why="too big" || why="The copy failed"
    printf '#!/bin/bash\n[[ $* == *-cf* ]] && truncate -s %s %q\nexec /usr/bin/tar "$@"\n' \
        "$size" "$PLUGINS/bad/big" > /opt/stubs/tar
    chmod 0755 /opt/stubs/tar
    before=$(snapshot)
    out=$(PATH="/opt/stubs:$PATH" timeout 60 bash "$APPROVE" approve --yes bad 2>&1)
    is "$?" "1" "a plugin that grows to $size during the copy is refused"
    has "$out" "$why" "...with the reason"
    is "$(snapshot)" "$before" "...and nothing changes"
    rm -f "$PLUGINS/bad/big" /opt/stubs/tar
done
mv "$PLUGINS/bad/config" "$PLUGINS/bad/conf"
refuse bad "a folder with no manifest" "not a plugin"
rm -r "$PLUGINS/bad"
ln -s /etc "$PLUGINS/etc"
refuse etc "a plugin folder that is a link to /etc" "is a link or a file"
rm "$PLUGINS/etc"
refuse gone "a plugin that does not exist" "no plugin gone"
plugin other 1.0
chmod 0775 "$PROG"
refuse other "a program folder that a group can write" "$PROG can be written by another user"
chmod 0755 "$PROG"
if [[ -n ${foreign:-} ]]; then
    chown 1 "$APPROVED"
    refuse other "a folder of approved copies that another user owns" "does not belong to root"
    rm -f "$APPROVED/.lock"
    ln -s /opt/through-the-lock "$APPROVED/.lock"
    run remove demo
    is "$rc" "1" "...by remove too"
    [[ -e /opt/through-the-lock ]] && bad "remove wrote through a link" || ok "...and it writes through no link"
    rm "$APPROVED/.lock"
    chown 0 "$APPROVED"
    chown 1 "$APPROVED/demo/config/plugin.config.php"
    has "$(state demo)" "not approved (" "list: a copy that the services refuse is not approved"
    chown 0 "$APPROVED/demo/config/plugin.config.php"
fi
is "$(state demo)" "approved" "list: approved again"
# Files that take hours to read: list must not read them to the end.
truncate -s 4T "$PLUGINS/demo/big" "$PLUGINS/other/config/plugin.config.php"
out=$(timeout 40 bash "$APPROVE" list 2>&1)
is "$?" "0" "list ends when an uploaded plugin has huge files"
has "$out" "changed since" "...and the big plugin is not the approved one"
rm "$PLUGINS/demo/big"
plugin other 1.0
# 100 names of one file of 10 MB are 1000 MB to read.
truncate -s 10M "$PLUGINS/demo/name0"
for i in {1..99}; do ln "$PLUGINS/demo/name0" "$PLUGINS/demo/name$i"; done
refuse demo "a plugin that is big because of hard links" "too big"
rm "$PLUGINS/demo"/name*
plugin _own 1.0
run approve --yes _own
is "$rc" "0" "a name that starts with _ works, as on the web pages"
run remove _own
rm -r "$PLUGINS/_own"
# The folder of an approved plugin is now a link to a lot of files.
mkdir /opt/elsewhere
cp -a "$PLUGINS/demo/." /opt/elsewhere/
mv "$PLUGINS/demo" "$PLUGINS/demo.x"
ln -s /opt/elsewhere "$PLUGINS/demo"
truncate -s 4T /opt/elsewhere/big
out=$(timeout 20 bash "$APPROVE" list 2>&1)
is "$?" "0" "list does not read through a plugin folder that is a link"
has "$out" "and now a link" "...and says that it is one"
rm "$PLUGINS/demo"
# The same, but the folder is swapped after list looked at it.
mv "$PLUGINS/demo.x" "$PLUGINS/demo"
printf '#!/bin/bash\n/usr/bin/du "$@"\n[[ -d %q/demo && ! -L %q/demo ]] && mv %q/demo %q/demo.x && ln -s /opt/elsewhere %q/demo\nexit 0\n' \
    "$PLUGINS" "$PLUGINS" "$PLUGINS" "$PLUGINS" "$PLUGINS" > /opt/stubs/du
chmod 0755 /opt/stubs/du
out=$(PATH="/opt/stubs:$PATH" timeout 20 bash "$APPROVE" list 2>&1)
is "$?" "0" "...nor one that becomes a link while list runs"
[[ -L $PLUGINS/demo ]] && ok "...(the swap happened)" || bad "the folder was not swapped"
rm "$PLUGINS/demo" /opt/stubs/du
mv "$PLUGINS/demo.x" "$PLUGINS/demo"
rm -r /opt/elsewhere
is "$(state demo)" "approved" "the plugin itself is still approved"
# A pipe in place of a file, after list looked: reading it never ends.
printf '#!/bin/bash\n[[ $1 == 60 ]] && shift && set -- 1 "$@"\nexec /usr/bin/timeout "$@"\n' > /opt/stubs/timeout
printf '#!/bin/bash\n[[ $PWD == %q && $1 == -- ]] && exec cat /opt/pipe\nexec /usr/bin/sha256sum "$@"\n' "$PLUGINS/demo" > /opt/stubs/sha256sum
mkfifo /opt/pipe
chmod 0755 /opt/stubs/*
out=$(PATH="/opt/stubs:$PATH" timeout 40 bash "$APPROVE" list 2>&1)
is "$?" "0" "list ends when a file is swapped for a pipe"
rm /opt/stubs/* /opt/pipe

# --- 6. disable approves nothing ---------------------------------------------
echo "fog-plugin-uploads.sh:"
before=$(snapshot)
out=$(bash "$UPLOADS" disable 2>&1)
is "$?" "0" "disable works"
is "$(find "$PLUGINS" ! -user 0 | wc -l)" "0" "...and gives the plugins to root"
is "$(snapshot)" "$before" "...and approves nothing"
is "$(state other)" "not approved" "...so a plugin that was there is not approved"
has "$out" "approves nothing" "...and it says so"
has "$(bash "$UPLOADS" 2>&1)" "fog-plugin-approve.sh" "the usage names the command that does"

# --- 7. the installer --------------------------------------------------------
echo "installer:"
error_log=/opt/error.log
# shellcheck source=/dev/null
. "$FUNCS" >/dev/null 2>&1
fogprogramdir=$PROG
webdirdest=/opt/web
DB_name=fog
DB_password=x
sqloptionsuser=""
FOG_install_type=N
mkdir -p "$webdirdest/lib/plugins/shipped"
# The database: demo, other and shipped are installed, idle is not.
fakesql() {
    [[ -e /opt/no-database ]] && return 1
    printf 'demo\nother\nshipped\n'
}
sqlclient=fakesql
plugin shipped 1.0
plugin idle 1.0
before=$(snapshot)
cd "$REPO/bin" || exit 1
out=$(_installPluginApproval 2>&1)
cmp -s "$APPROVE" "$PROG/bin/fog-plugin-approve.sh" && ok "the command is in the program folder" \
    || bad "the command was not installed: $out"
is "$(stat -c '%u %a' "$PROG/bin/fog-plugin-approve.sh")" "0 755" "...with owner root and mode 0755"
is "$(snapshot)" "$before" "the installer approves nothing"
out=$(_reportUnapprovedPlugins 2>&1)
is "$?" "0" "the report never stops the install"
# `other` is a plugin that belongs to root, as one that an admin copied.
has "$out" "$PROG/bin/fog-plugin-approve.sh approve other" "it names a plugin of root, with the command"
no "$out" "approve demo" "not a plugin that is approved"
no "$out" "approve idle" "not a plugin that is not installed"
no "$out" "approve shipped" "not a plugin that ships with FOG"
touch /opt/no-database
has "$(_reportUnapprovedPlugins 2>&1)" "approve idle" "with no answer from the database it names every one"
rm /opt/no-database
has "$(sqlclient="" _reportUnapprovedPlugins 2>&1)" "approve idle" "with no database client too"
no "$(cat "$error_log")" "--password" "...and the password does not get into the log"
out=$(FOG_install_type=S _installPluginApproval 2>&1)
has "$out" "approve other" "a storage node says it, with the command"
no "$(_installPluginApproval 2>&1)" "approve other" "a main server says it only once, at the end"
printf '#!/bin/bash\nexit 124\n' > /opt/stubs/timeout
chmod 0755 /opt/stubs/timeout
has "$(PATH="/opt/stubs:$PATH"; _reportUnapprovedPlugins 2>&1)" "fog-plugin-approve.sh list" "with no list in time it says so"
rm /opt/stubs/timeout
has "$(BOOT_url_proto=http _reportNetbootProto 2>&1)" "approve other" "the last report of the installer holds it"
rm -rf "$APPROVED"
_installPluginApproval >/dev/null 2>&1
is "$(stat -c '%u %a' "$APPROVED")" "0 755" "a new server gets the empty folder"
is "$(names)" "" "...with nothing in it"
out=$(env -u FOG_program_dir bash "$PROG/bin/fog-plugin-approve.sh" approve --yes other 2>&1)
is "$?" "0" "the installed command finds its own program folder"
rm -rf "$PLUGINS"/*
is "$(_reportUnapprovedPlugins 2>&1)" "" "a server with no external plugin gets no report"

# --- 9. the restart ----------------------------------------------------------
echo "restart:"
# A small /etc in place of the one of this machine, with the init scripts.
mkdir -p /opt/etc/init.d /var/run/fog
cp -a /etc/passwd /etc/group /etc/ld.so.cache /etc/alternatives /opt/etc/ 2>/dev/null
if mount --bind /opt/etc /etc; then
    # As the scripts for Debian: "status" answers 0 for a stopped service too.
    for name in FOGRuns FOGStopped FOGBreaks; do
        cat > "/etc/init.d/$name" <<EOF
#!/bin/bash
PIDFILE=/var/run/fog/$name.pid
[[ \$1 == restart ]] || exit 0
echo $name >> /opt/restarted
[[ $name == FOGBreaks ]] && rm -f "\$PIDFILE"
exit 0
EOF
        chmod 0755 "/etc/init.d/$name"
    done
    sleep 300 </dev/null >/dev/null 2>&1 &
    pid=$!
    echo "$pid" > /var/run/fog/FOGRuns.pid
    plugin demo 3.0
    out=$(printf 'yes\nyes\n' | bash "$APPROVE" approve demo 2>&1)
    is "$?" "0" "a restart works"
    is "$(cat /opt/restarted)" "FOGRuns" "...of the service that runs, and starts no stopped one"
    echo "$pid" > /var/run/fog/FOGBreaks.pid
    out=$(printf 'yes\nyes\n' | bash "$APPROVE" approve demo 2>&1)
    is "$?" "1" "a service that does not come back is an error"
    has "$out" "FOGBreaks does not run" "...with its name"
    kill "$pid"
    run remove demo
    rm -rf "$PLUGINS/demo"
else
    bad "/etc could not be replaced"
fi

# --- remove ------------------------------------------------------------------
echo "remove:"
has "$(state other)" "approved (not in $PLUGINS)" "list: a copy whose plugin is gone"
run remove other
is "$rc" "0" "remove works"
is "$(names)" "" "...and leaves nothing"
run remove other
is "$rc" "1" "a second remove is an error"
finish
