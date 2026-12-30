#!/bin/bash
#
# bin/fog-service-code.sh builds the code folder of the root services again,
# without a full install (#3929, ADR 0069).
#
#   tests/fog-service-code-command.test.sh
#
# The real script runs as root in tests/lib/ns-root.sh, from a checkout in the
# scratch folder, which is /opt in there. systemctl is a fake that keeps a list
# of the services that run. What the copy holds and how it is swapped is in
# tests/root-service-code.test.sh, because the installer has the same functions.
#
# Pinned:
#   1. Only root can run it, and nothing gives the web server user a sudo rule.
#   2. It builds from the checkout of the script, or from the one it is given.
#   3. It stops the services that run, also one that systemd waits to start again,
#      and starts those and no other one. One that does not start is an error.
#   4. It refuses the web folder, a source with no plugins, a folder that is not
#      there, and a server whose services do not use the copy. Then nothing is
#      stopped and nothing is changed.
#   5. After a failed swap the services run again.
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
finish() {
    printf '\n%d passed, %d failed\n' "$PASS" "$FAIL"
    [[ $FAIL -eq 0 ]]
    exit
}

if [[ ${1:-} != --as-root ]]; then
    if [[ $EUID -ne 0 ]]; then
        out=$(bash "$REPO/bin/fog-service-code.sh" 2>&1)
        is "$?" "1" "a user who is not root is refused"
        has "$out" "Run this as root" "...and told why"
    fi
    is "$(grep -rlE 'fog-service-code' "$REPO/packages" "$REPO/lib" 2>/dev/null)" "" \
        "no helper of the web server user knows the command"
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
copy=/opt/fog/lib/web

# A checkout: the real scripts, and a small packages/web.
checkout() {
    mkdir -p "$1/bin" "$1"/packages/web/{commons,src/Base,vendor,lib/plugins,maintenance}
    cp "$REPO/bin/fog-service-code.sh" "$1/bin/"
    cp -r "$REPO/lib" "$1/lib"
    local f
    for f in commons/base.inc.php commons/init.php src/Base/System.php vendor/autoload.php maintenance/node_creds.php maintenance/main_node_key.php; do
        echo '<?php' > "$1/packages/web/$f"
    done
    echo "$2" > "$1/packages/web/commons/tag"
}
checkout /opt/one first
checkout /opt/two second

# The server. FOG_os_id 4 is Arch, whose config.sh asks the machine nothing.
mkdir -p /opt/fog/service/lib /opt/fog/lib /opt/www/fog/lib/plugins /opt/shim
cp "$REPO/packages/service/lib/service_lib.php" /opt/fog/service/lib/
cat > /opt/fog/.fogsettings <<'SETTINGS'
FOG_os_id='4'
FOG_os_name='Arch'
FOG_install_type='N'
DB_host='localhost'
DB_name='fog'
DB_user='fogmaster'
DB_password='secret'
WEB_docroot='/opt/www/'
WEB_root='/fog/'
SVC_user='fogproject'
NET_fog_server_ip='127.0.0.1'
SETTINGS
cat > /opt/shim/systemctl <<'SHIM'
#!/bin/bash
# is-active [--quiet] X | stop X | start X. The file of a service has its state.
# "restarts" is one that waits for its restart, and has it after one question.
service="${!#}"
service="${service%.service}"
case $1 in
    is-active)
        state=$(cat "/opt/running/$service" 2>/dev/null) || state=inactive
        [[ $state == restarts ]] && state=activating && echo active > "/opt/running/$service"
        [[ $2 == --quiet ]] || echo "$state"
        [[ $state == active ]]
        ;;
    stop) rm -f "/opt/running/$service"; echo "stop $service" >> /opt/calls ;;
    start)
        [[ ! -e /opt/signal ]] || kill -TERM "$PPID"
        echo "start $service" >> /opt/calls
        [[ ! -e /opt/broken/$service ]] && echo active > "/opt/running/$service"
        ;;
esac
SHIM
chmod +x /opt/shim/systemctl
export PATH="/opt/shim:$PATH" systemctl=yes

run() {
    rm -rf /opt/running /opt/calls
    mkdir /opt/running
    touch /opt/calls
    echo active > /opt/running/FOGScheduler
    echo active > /opt/running/FOGPluginRunner
    # These ended with an error, and systemd waits to start them again.
    echo activating > /opt/running/FOGImageSize
    echo restarts > /opt/running/FOGPingHosts
    out=$(cd /opt && bash /opt/one/bin/fog-service-code.sh "$@" 2>&1)
    rc=$?
}
tag() { cat "$copy/commons/tag" 2>/dev/null; }
services() { sort /opt/calls | tr '\n' ' '; }

run
is "$rc|$(tag)" "0|first" "it builds the copy from the checkout of the script"
has "$out" "$copy is built from /opt/one/packages/web" "...and says so"
all="FOGImageSize FOGPingHosts FOGPluginRunner FOGScheduler"
is "$(services)" "$(printf 'start %s ' $all; printf 'stop %s ' $all)" \
    "it stops the services that run or wait for a restart, and starts those and no other one"
is "$(stat -c '%u %a' "$copy/commons/config.class.php")" "0 600" "the password file is root's"
run /opt/two
is "$rc|$(tag)" "0|second" "it takes a checkout"
run one/packages/web
is "$rc|$(tag)" "0|first" "it takes a packages/web folder, also one named from where root is"
# A signal while a service starts. The shim sends it to the command. TERM, since
# bash goes on after an INT that did not end its child.
touch /opt/signal
run
rm /opt/signal
is "$(ls /opt/running | tr '\n' ' ')" "$all " "a signal does not leave the services stopped"
mkdir /opt/broken
touch /opt/broken/FOGScheduler /opt/broken/FOGImageSize
run
is "$rc|$(ls /opt/running | tr '\n' ' ')" "1|FOGPingHosts FOGPluginRunner " "a service that does not start is an error, and the others start"
has "$out" "did not start: FOG" "...that names it"
for service in FOGScheduler FOGImageSize; do
    has "${out##*did not start}" "$service" "...also $service"
done
rm -r /opt/broken

refuses() {
    is "$rc|$(tag)|$(services)" "1|first|" "it refuses $1: the copy stays and no service is stopped"
    has "$out" "$2" "...and says why"
}
run /opt/www/fog
refuses "the web folder" "is the web folder"
ln -s /opt/www/fog /opt/link
run /opt/link
refuses "a link to the web folder" "is the web folder"
run /opt/nothing
refuses "a folder that is not there" "cannot be read"
rmdir /opt/two/packages/web/lib/plugins
run /opt/two
refuses "a source with no plugins" "bin/fetch-plugins.sh"
mkdir /opt/two/packages/web/lib/plugins
rm -r /opt/two/packages/web/vendor
run /opt/two
refuses "a source that is not complete" "vendor could not be copied"
run --bogus
refuses "an option it does not know" "Usage:"
run /opt/one /opt/two
refuses "two sources" "Usage:"
echo '<?php' > /opt/fog/service/lib/service_lib.php
run
refuses "a server whose services do not use the copy" "Run installfog.sh first"
cp "$REPO/packages/service/lib/service_lib.php" /opt/fog/service/lib/
mv /opt/fog/.fogsettings /opt/settings
run
refuses "a machine with no FOG" "There is no FOG installation"
mv /opt/settings /opt/fog/.fogsettings

# The lock file is a folder, so the swap cannot begin.
rm -f /opt/fog/lib/.web.lock
mkdir /opt/fog/lib/.web.lock
run /opt/one
is "$rc|$(tag)" "1|first" "a failed swap is an error, and the old copy stays"
is "$(ls /opt/running | tr '\n' ' ')" "$all " "...and the services run again"
finish
