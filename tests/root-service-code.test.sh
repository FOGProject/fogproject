#!/bin/bash
#
# The FOG services that run as root load FOG's code from a copy that only root
# can change, and never from the web folder (#3929, ADR 0069).
#
#   tests/root-service-code.test.sh
#
# The web server user owns the web folder. A file that it plants there must not
# run as root. The real functions of the installer build the copy, and the real
# FOGTaskScheduler starts on it, as root in tests/lib/ns-root.sh. This file runs
# itself again in there, with the scratch folder as /opt. The code that the
# service loads is a small fake, which writes down the folder it ran from. Two
# cases use the real packages/web: a service, and main_node_key.php (#3930).
#
# Pinned:
#   1. The order in installfog.sh, for a full server and for a storage node.
#   2. Root loads the copy, another user the web folder, an unknown user the
#      copy. A planted file never runs as root, also on an upgrade from an
#      older release and with old files in the web folder (--oldcopy).
#   3. What is in the copy, and who can read and change it.
#   4. Root refuses a copy that is missing, not complete, of another owner,
#      writable for others or reached through a link, and the web folder. It
#      says so in one line that names the installer: on stderr, and without
#      systemd in the system log too.
#   5. A failed build or a failed swap keeps the old copy and is an error. With
#      -X, no step of the installer runs a script of that old copy (#3930).
#   6. Two installers at once leave one complete copy.
#   7. installUtilities keeps the copy, and its password file stays closed.
#   8. removeRootCode, for revertfog.sh.
#
# Exit status 0 = pass or skip, 1 = fail.

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
REPO="$(cd "$HERE/.." && pwd)"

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
    # --- 1. the order in the installer --------------------------------------
    # The bare calls, one on each line. Each arm starts at its web step.
    steps() {
        awk '/^ +\[Ss\]\)$/ { arm = "node" } /^ +\[Nn\]\)$/ { if (arm == "node") arm = "full" }
            arm == want && NF == 1 && $1 ~ /^(downloadplugins|buildRootCode|stopInitScript|configureMinHttpd|configureHttpd|installRootCode|installFOGServices|updateDB|configureFOGService|installUtilities)$/ { printf "%s ", $1 }' \
            want="$1" "$REPO/bin/installfog.sh"
    }
    is "$(steps node)" "downloadplugins buildRootCode stopInitScript configureMinHttpd installRootCode installFOGServices configureFOGService installUtilities " \
        "a storage node builds the copy before the web folder changes, and swaps it before the services start"
    is "$(steps full)" "downloadplugins buildRootCode configureHttpd installRootCode installFOGServices updateDB configureFOGService installUtilities " \
        "a full server does the same, before updateDB"
    is "$(awk 'NF == 1 && $1 ~ /^(checkRootCodeParent|configureUsers|configureMySql|downloadplugins)$/ { print $1; exit }' "$REPO/bin/installfog.sh")" \
        "checkRootCodeParent" "the folders above are checked before anything changes or stops"

    WORK="$(mktemp -d)" || exit 1
    chmod 0755 "$WORK"
    trap 'rm -rf "$WORK"' EXIT
    if ! bash "$HERE/lib/ns-root.sh" --probe 2>/dev/null; then
        echo "  SKIP  the cases that need root: no user and mount namespaces here"
        finish
    fi
    bash "$HERE/lib/ns-root.sh" "$WORK" bash "$HERE/$(basename "${BASH_SOURCE[0]}")" --as-root || FAIL=$((FAIL + 1))
    finish
fi

[[ -n ${FOG_NS_ROOT:-} ]] || { echo "ERROR: --as-root is only for tests/lib/ns-root.sh" >&2; exit 1; }
umask 022
webuid=$(id -u daemon)
touch /opt/probe
chown "$webuid" /opt/probe 2>/dev/null || { echo "  SKIP  this machine has no subordinate IDs"; exit 0; }
# Outside, nobody can remove a file of $webuid.
trap 'chown -hR 0:0 /opt/*' EXIT

# --- the installer, as far as these functions read it ------------------------
# shellcheck source=/dev/null
. "$REPO/lib/common/functions.sh" >/dev/null 2>&1
dots() { :; }
setSELinuxContext() { :; }
stopInitScript() { echo "stopped, copy: $(cat "$copy/commons/tag" 2>/dev/null)" >> /opt/order; }
exitFail=1
error_log=/opt/error.log
apacheuser=daemon
fogprogramdir=/opt/fog
servicesrc="$REPO/packages/service"
servicedst=/opt/fog/service
servicelogs=/opt/fog/log
webdirdest=/opt/www/fog/
webdirsrc=/opt/src
workingdir="$REPO/bin"
tftpdirdst=/opt/tftp
snapindir=/opt/snapins
DB_host=127.0.0.1 DB_name=fog DB_user=fogmaster DB_password="it's a \\ secret"
NET_interface=lo NET_fog_server_ip=127.0.0.1 SVC_user=fogproject SVC_password=svc WEB_root=/fog/
copy=/opt/fog/lib/web

# A small packages/web. Its base.inc.php writes down who ran it and from where.
source_tree() {
    mkdir -p "$1"/{commons,src/Base,vendor,lib/plugins/shipped,maintenance,management}
    cat > "$1/commons/base.inc.php" <<'PHP'
<?php
file_put_contents(getenv('RAN'), 'uid ' . posix_getuid() . ' ran ' . __DIR__ . "\n", FILE_APPEND);
exit(0);
PHP
    local f
    for f in commons/init.php src/Base/System.php vendor/autoload.php lib/plugins/shipped/x.php maintenance/{node_creds,main_node_key,other}.php; do
        echo '<?php' > "$1/$f"
    done
    echo "$2" > "$1/commons/tag"
}
# Starts the real scheduler as $1: root, web, or unknown (no posix_geteuid()).
# Sets rc, err (stderr) and ran (what base.inc.php wrote).
export RAN=/opt/ran
start() {
    local -a as=()
    local -a opt=()
    [[ $1 == web ]] && as=(setpriv --reuid="$webuid" --regid="$webuid" --clear-groups)
    [[ $1 == unknown ]] && opt=(-d disable_functions=posix_geteuid)
    : > "$RAN"
    chmod 0666 "$RAN"
    err=$("${as[@]}" php "${opt[@]}" "$servicedst/FOGTaskScheduler/FOGTaskScheduler" 2>&1 >/dev/null)
    rc=$?
    ran=$(cat "$RAN")
}
refused() {
    start "${who:-root}"
    is "$rc|$ran" "1|" "${who:-root} refuses $1, and loads no code"
    is "$(grep -c . <<< "$err")" "1" "...with one line"
    has "$err" "$2" "...that says why"
    has "$err" "bin/installfog.sh" "...and names the installer"
}
rebuild() {
    rm -rf /opt/fog/lib/web
    buildRootCode >/dev/null && installRootCode >/dev/null || bad "the copy could not be built again: $(tail -3 $error_log)"
}

# --- 2. who loads what -------------------------------------------------------
# A server of an older release: its services, its lib/, and a web folder that the
# web server user owns, with files that the new release does not have.
source_tree /opt/src new
source_tree /opt/www/fog planted
echo '<?php' > /opt/www/fog/src/Base/Planted.php
chown -R "$webuid:$webuid" /opt/www/fog
mkdir -p /opt/fog/lib/common /opt/fog/lib/gone /opt/fog/service/etc
echo "<?php define('WEBROOT','/opt/www/fog/');" > /opt/fog/service/etc/config.php
echo old > /opt/fog/lib/gone/old.sh
chown "$webuid" /opt/fog /opt/fog/lib
chmod 0775 /opt/fog /opt/fog/lib

buildRootCode >/dev/null
is "$?" "0" "the copy is built"
is "$(stat -c '%u %a' /opt/fog /opt/fog/lib | tr '\n' ' ')" "0 755 0 755 " "...and only root can change the folders above it"
[[ ! -e $copy ]] && ok "...beside its place: nothing is in use yet" || bad "buildRootCode put the copy in place"
installRootCode >/dev/null
is "$?" "0" "the copy is put in place"
is "$(cat /opt/order)" "stopped, copy: " "the services are stopped before it"
installFOGServices >/dev/null

start root
is "$rc|$ran" "0|uid 0 ran $copy/commons" "a service of root loads the copy"
start web
is "$rc|$ran" "0|uid $webuid ran /opt/www/fog/commons" "a service of the web server user loads the web folder"
start unknown
is "$rc|$ran" "0|uid 0 ran $copy/commons" "a service of a user that cannot be read loads the copy"
[[ ! -e $copy/src/Base/Planted.php ]] && ok "a file that is only in the web folder is not in the copy" \
    || bad "the copy was made from the web folder"

# --- 3. what is in the copy --------------------------------------------------
is "$(find "$copy" ! -user 0 | wc -l)" "0" "all of it belongs to root"
is "$(find "$copy" -perm /022 | wc -l)" "0" "nobody else can change it"
is "$(find "$copy" ! -perm -004)" "$copy/commons/config.class.php" "everybody can read it, but not the password file"
is "$(stat -c '%u %a' "$copy/commons/config.class.php")" "0 600" "only root can read the password file"
is "$(php -r 'require $argv[1]; new Config(); echo DATABASE_PASSWORD, "|", DATABASE_NAME, "|", FOG_SCHEMA_INSTALL_TOKEN;' "$copy/commons/config.class.php")" \
    "$DB_password|fog|" "it has the password of the database, and no token for the schema page"
is "$(php -r 'require $argv[1]; echo FOG_WEB_DIR, "|", FOG_BASE_DIR;' "$copy/commons/fogpaths.php")" \
    "/opt/www/fog|/opt/fog" "fogpaths.php in the copy names the web folder"
[[ -f $copy/lib/plugins/shipped/x.php ]] && ok "the plugins that come with FOG are in it" || bad "a plugin that comes with FOG is missing"
is "$(ls -A "$copy/maintenance" "$copy/management/languages" | tr '\n' ' ')" \
    "$copy/maintenance: main_node_key.php node_creds.php  $copy/management/languages: " "of the other folders it has only what root needs"

# A checkout can hold the generated files of another server, and links.
echo "<?php class Config { } // server-x" > /opt/src/commons/config.class.php
echo "<?php // server-x" > /opt/src/commons/fogpaths.php
ln -s /opt/www/fog/lib/plugins/shipped /opt/src/lib/plugins/linked
rebuild
is "$(grep -l server-x "$copy"/commons/*.php)" "" "the generated files of the source are not used"
[[ ! -L $copy/lib/plugins/linked ]] && ok "a link to a plugin elsewhere is left out" || bad "a link to a plugin is in the copy"
rm -f /opt/src/commons/config.class.php /opt/src/commons/fogpaths.php /opt/src/lib/plugins/linked
(
    DB_user=fogstorage
    rebuild
    php -r 'require $argv[1]; new Config(); echo DATABASE_NAME;' "$copy/commons/config.class.php"
) > /opt/node
is "$(cat /opt/node)" "fog_node" "on a storage node it names the database of the node"
rebuild

# The real packages/web. There is no database, so the start fails, but by then
# the boot has loaded its files.
(
    webdirsrc="$REPO/packages/web"
    buildRootCode >/dev/null && installRootCode >/dev/null
) || bad "the real packages/web could not be built: $(tail -3 $error_log)"
echo '<?php register_shutdown_function(function () {
    file_put_contents("/opt/included", implode("\n", get_included_files()) . "\n");
});' > /opt/prepend.php
timeout 50 php -d auto_prepend_file=/opt/prepend.php "$servicedst/FOGTaskScheduler/FOGTaskScheduler" >/opt/boot 2>&1
grep -qxF "$copy/src/Base/LoadGlobals.php" /opt/included && ok "the real boot runs from the copy" \
    || bad "the real boot did not load LoadGlobals from the copy: $(tail -3 /opt/boot)"
is "$(grep -vE '^(/opt/fog/(lib/web|service)/|/opt/prepend\.php$)' /opt/included)" "" "...and loads no file from anywhere else"
# The same for the step of the installer that runs a script of the copy (#3930).
(
    php() { timeout 50 php -d auto_prepend_file=/opt/prepend.php "$@"; }
    php_apk=""
    _enrollMainNodeKey
) >/opt/boot 2>&1
grep -qxF "$copy/maintenance/main_node_key.php" /opt/included && grep -qxF "$copy/src/Base/LoadGlobals.php" /opt/included \
    && ok "the real main_node_key.php runs from the copy" \
    || bad "the real main_node_key.php did not load LoadGlobals from the copy: $(tail -3 /opt/boot)"
is "$(grep -vE '^(/opt/fog/lib/web/|/opt/prepend\.php$)' /opt/included)" "" "...and loads no file from anywhere else"
rebuild

# --- 4. what root refuses ----------------------------------------------------
rm -rf "$copy"
refused "a missing copy" "$copy is missing"
rebuild
rm "$copy/src/Base/System.php"
refused "a copy with a file missing" "is not complete"
rebuild
rm "$copy/.fog-root-code"
refused "a copy that was not finished" "is not a complete copy"
rebuild
chown "$webuid" "$copy/src/Base/System.php"
refused "a copy with a file of another user" "System.php does not belong to root"
who=unknown refused "the same copy" "System.php does not belong to root"
rebuild
chmod 0664 "$copy/src/Base/System.php"
refused "a copy with a file that a group can write" "System.php can be changed by another user"
rebuild
chmod 0777 "$copy/lib/plugins"
refused "a copy with a folder that others can write" "plugins can be changed by another user"
rebuild
ln -s /opt/www/fog/src/Base/Planted.php "$copy/src/Base/Planted.php"
refused "a copy with a link in it" "Planted.php is a link"
rm -rf "$copy"
ln -s /opt/www/fog "$copy"
refused "a link to the web folder in place of the copy" "$copy is a link"
rm -f "$copy"
rebuild
chown "$webuid" /opt/fog/lib
refused "a copy in a folder of another user" "/opt/fog/lib does not belong to root"
chown 0 /opt/fog/lib
chmod 0775 /opt
refused "a copy below a folder that a group can write" "/opt can be changed by another user"
start web
is "$rc|$ran" "0|uid $webuid ran /opt/www/fog/commons" "...and the services of the web server user run as before"
chmod 0755 /opt

cp -a /opt/fog/service/etc/config.php /opt/config.new
echo "<?php define('WEBROOT','/opt/www/fog/');" > /opt/fog/service/etc/config.php
refused "the config.php of an older installer" "/opt/www/fog does not belong to root"
cp -a /opt/www /opt/www.web
chown -R 0:0 /opt/www
refused "the web folder also when all of it belongs to root" "/opt/www/fog is not a complete copy"
rm -rf /opt/www
mv /opt/www.web /opt/www
cp -a /opt/config.new /opt/fog/service/etc/config.php

# The system log, where there is one to listen on.
logsock=$(readlink /dev/log)
if [[ $logsock == /run/* ]]; then
    mkdir -p "$(dirname "$logsock")"
    listen() {
        rm -f "$logsock" /opt/syslog
        timeout 20 php -r '
            $s = stream_socket_server("udg://" . $argv[1], $e, $m, STREAM_SERVER_BIND);
            touch("/opt/listening");
            stream_set_timeout($s, 10);
            while (false !== ($line = stream_socket_recvfrom($s, 4096)) && "end" !== $line) {
                file_put_contents("/opt/syslog", $line . "\n", FILE_APPEND);
            }' "$logsock" &
        while [[ ! -e /opt/listening ]] && kill -0 $! 2>/dev/null; do sleep 0.05; done
        rm -rf "$copy" /opt/listening
        start root
        php -r 'stream_socket_sendto(stream_socket_client("udg://" . $argv[1]), "end");' "$logsock"
        wait $!
    }
    rmdir /run/systemd/system 2>/dev/null
    listen
    is "$(grep -c 'bin/installfog.sh' /opt/syslog 2>/dev/null)" "1" "without systemd (OpenRC) the line is in the system log, once"
    mkdir -p /run/systemd/system
    listen
    is "$(cat /opt/syslog 2>/dev/null)|$(grep -c 'bin/installfog.sh' <<< "$err")" "|1" "with systemd it is only on stderr, which is the journal"
    rmdir /run/systemd/system
    rebuild
else
    echo "  SKIP  the system log: /dev/log is not a link into /run here"
fi

# --- 5. a failure keeps the old copy -----------------------------------------
state() { (cd "$copy" && find . -exec stat -c '%n %i %u %a' {} + | sort | sha256sum); }
leftovers() { find /opt/fog/lib -maxdepth 1 -name '.web.*' ! -name .web.lock | wc -l; }
before=$(state)
failed() {
    is "$1" "1" "$2 is an error"
    has "$out" "$3" "...that says why"
    is "$(state)" "$before" "...and the old copy stays as it is"
    is "$(leftovers)" "0" "...with nothing left beside it"
}
mv /opt/src/vendor /opt/vendor
out=$(buildRootCode 2>&1); failed $? "a source with no vendor/" "/opt/src/vendor could not be copied"
out=$(exitFail=""; buildRootCode 2>&1; echo "went on")
no "$out" "went on" "without -X the installer ends there"
rootCodeStage=""
out=$(installRootCode 2>&1)
is "$?|$(state)" "1|$before" "with -X the swap is left out"
is "$(_rootCodeScript main_node_key.php)" "$copy/maintenance/main_node_key.php" "a step of the installer runs a script of the copy that this run installed"
is "$(installRootCode >/dev/null 2>&1; _rootCodeScript main_node_key.php; echo "rc $?")" \
    "$copy/maintenance/main_node_key.php was not installed in this run. Run the installer again"$'\n'"rc 1" \
    "...and not one of an older copy, after a swap that was left out"
is "$(rootCodeStage=/opt/gone; _swapRootCode() { return 1; }; installRootCode >/dev/null 2>&1; _rootCodeScript main_node_key.php >/dev/null; echo "rc $?")" \
    "rc 1" "...or that failed"
mv /opt/vendor /opt/src/vendor
mkfifo /opt/src/src/pipe
out=$(buildRootCode 2>&1); failed $? "a pipe in the source" "/opt/src/src/pipe is a link or a special file"
rm /opt/src/src/pipe
chmod 0775 /opt
out=$(buildRootCode 2>&1); failed $? "a folder above that a group can change" "/opt can be changed by an account other than root"
early() { out=$(fogprogramdir=$1; checkRootCodeParent 2>&1); echo "$?|$(grep -c 'No database or FOG file changes' <<< "$out")"; }
is "$(early /opt/fog)" "1|1" "...and the check before the install finds it too"
is "$(early /opt/new/fog)" "1|1" "...also for a program folder that is not there yet"
is "$([[ -e /opt/new ]] && echo made)" "" "...and makes nothing"
chmod 0755 /opt
mkdir -m 0777 /opt/pub
mkdir /opt/theirs
chown "$webuid" /opt/theirs
ln -s /opt/theirs /opt/pub/fog
out=$(fogprogramdir=/opt/pub/fog; buildRootCode 2>&1); failed $? "a program folder behind a link that another user can change" "reached through a link"
is "$(early /opt/pub/fog)" "1|1" "...which the check before the install finds too"
is "$(stat -c %u /opt/theirs)" "$webuid" "...and root changes nothing behind the link"
is "$(early /opt/fog)|$(early /opt/new/fog)" "0|0|0|0" "that check accepts folders that only root can change"
ln -s /opt/fog /opt/link
is "$(early /opt/link)" "0|0" "...also through a link that only root can change"
rm /opt/link
ln -s /opt/gone /opt/link
is "$(early /opt/link)" "1|1" "...but not a link to a folder that is gone"
rm /opt/link
has "$(cd /opt/fog && timeout 5 bash -c "$(declare -f _notRootOnlyUpward _rootOnlyDir)"'; _notRootOnlyUpward .')" "cannot be resolved" "a path that is not absolute is refused, and the search ends"
chown "$webuid" /opt/fog
is "$(early /opt/fog)" "0|0" "...and leaves the owner of the program folder to the install, which repairs it"
chown 0 /opt/fog
out=$(
    eval "real_$(declare -f writeFogConfig)"
    writeFogConfig() { stat -c '%a %s' "$1" > /opt/when; real_writeFogConfig "$@"; }
    buildRootCode 2>&1
    rm -rf "$rootCodeStage"
)
is "$(cat /opt/when)" "600 0" "the password file is closed before the password goes in"
out=$(writeFogConfig() { return 1; }; buildRootCode 2>&1); failed $? "a configuration that cannot be written" "configuration could not be written"

buildRootCode >/dev/null
out=$(
    mv() { [[ $2 == "$rootCodeStage" ]] && return 1; command mv "$@"; }
    _swapRootCode "$rootCodeStage" "$copy"
    echo "rc $?"
)
is "$out|$(state)" "rc 1|$before" "a swap that fails puts the old copy back"
rm -rf "$rootCodeStage"
is "$(leftovers)" "0" "...with nothing left beside it"

config=$(cat /opt/fog/service/etc/config.php)
out=$(
    exitFail=""
    dots() { echo "step: $1"; }
    mv() { [[ ${!#} == */etc/config.php ]] && return 1; command mv "$@"; }
    installFOGServices 2>&1
)
is "$(grep '^step: ' <<< "$out" | tail -1)" "step: Writing the FOG service configuration" "an etc/config.php that cannot be written ends the installer"
is "$(ls -A /opt/fog/service/etc)|$(cat /opt/fog/service/etc/config.php)" "config.php|$config" "...and the old one stays"

# No space: a small file system for lib/, with the copy already in it.
mkdir /opt/small
cp -a /opt/fog/lib/. /opt/small/
mount -t tmpfs -o size=400k,mode=0755 tmpfs /opt/fog/lib
cp -a /opt/small/. /opt/fog/lib/
before=$(state)
head -c 600000 /dev/zero > /opt/src/src/big.php
out=$(buildRootCode 2>&1); failed $? "a disk with no space" "/opt/src/src could not be copied"
rm /opt/src/src/big.php
umount /opt/fog/lib
start root
is "$rc|$ran" "0|uid 0 ran $copy/commons" "a service of root still runs after all of that"

# --- 6. two installers -------------------------------------------------------
source_tree /opt/src2 second
one() { local i; for i in 1 2 3 4; do buildRootCode "$1" >/dev/null && installRootCode >/dev/null || echo "failed" >> /opt/two; done; }
one /opt/src & first=$!
one /opt/src2 & second=$!
wait $first $second
is "$(cat /opt/two 2>/dev/null)" "" "two installers at once both finish"
is "$(leftovers)" "0" "...and leave nothing behind"
start root
is "$rc|$ran" "0|uid 0 ran $copy/commons" "...and the copy is complete"
mkdir /opt/fog/lib/.web.new.old /opt/fog/lib/.web.new.now /opt/fog/lib/.web.old.killed
touch -d '2 days ago' /opt/fog/lib/.web.new.old /opt/fog/lib/.web.old.killed
buildRootCode >/dev/null
[[ -e /opt/fog/lib/.web.old.killed ]] && ok "a copy that a killed swap moved away stays until there is a new one" \
    || bad "the build removed a copy that can be the only one"
installRootCode >/dev/null
is "$(find /opt/fog/lib -maxdepth 1 -name '.web.*' ! -name .web.lock)" "/opt/fog/lib/.web.new.now" \
    "what a killed run left goes, and not the folder of a run of now"
rmdir /opt/fog/lib/.web.new.now

# --- 7. the utilities --------------------------------------------------------
before=$(state)
installUtilities >/dev/null
is "$(state)" "$before" "installUtilities does not touch the copy: same files, password file closed"
[[ ! -e /opt/fog/lib/gone && -f /opt/fog/lib/common/functions.sh ]] && ok "...and still replaces the rest of lib/" \
    || bad "installUtilities did not replace lib/"
is "$(find /opt/fog/lib /opt/fog/utils \( ! -user 0 -o -perm /022 \) | wc -l)" "0" "...which only root can change"
start root
is "$rc|$ran" "0|uid 0 ran $copy/commons" "...and a service of root runs"
[[ ! -e $REPO/lib/web ]] && ok "lib/ of the checkout has no web/ that would clash" || bad "lib/web in the checkout would hide the copy"

# lib/ is a folder of its own, as installUtilities has always made it.
mv /opt/fog/lib /opt/elsewhere
ln -s /opt/elsewhere /opt/fog/lib
rebuild
[[ ! -L /opt/fog/lib && -f $copy/.fog-root-code ]] && ok "a link at lib/ is replaced by a folder" || bad "the copy is behind a link at lib/"
installUtilities >/dev/null

# The program folder reached through a link of root, and another service folder.
mv /opt/fog /opt/data
ln -s /opt/data /opt/fog
installFOGServices >/dev/null
start root
is "$rc|$ran" "0|uid 0 ran /opt/data/lib/web/commons" "a program folder that is a link of root works"
rm /opt/fog
mv /opt/data /opt/fog
installFOGServices >/dev/null

# Root runs the service files, so nobody else may change them.
chown -R "$webuid" /opt/fog/service
chmod -R g+w /opt/fog/service
ln -sf /opt/www/fog/evil.php /opt/fog/service/etc/config.php
installFOGServices >/dev/null
is "$(find /opt/fog/service \( ! -user 0 -o -perm /022 \) | wc -l)" "0" "the service files and etc/config.php are only root's"
[[ ! -e /opt/www/fog/evil.php && ! -L /opt/fog/service/etc/config.php ]] && ok "...and a link at config.php is replaced, not followed" \
    || bad "config.php was written through a link"

# --- 8. the revert -----------------------------------------------------------
buildRootCode >/dev/null
mkdir /opt/fog/lib/.web.old.killed
cp -a "$copy" /opt/fog/lib/.web.old.killed/web
removeRootCode
is "$?" "0" "removeRootCode works"
is "$(find /opt/fog/lib -name config.class.php)" "" "...the copy is gone, and those that a stopped installer left"
[[ ! -e $copy ]] || bad "the copy is still there"
is "$(cat /opt/fog/service/etc/config.php)" "<?php define('WEBROOT','/opt/www/fog/');" "...and config.php is that of an older release"
finish
