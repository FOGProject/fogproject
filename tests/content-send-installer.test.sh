#!/bin/bash
#
# Guards the installer half of the send path (#2504, ADR 0046 step 1).
#
#   tests/content-send-installer.test.sh
#
# FOG\Net\ContentSender hands a file under the image store to the web server.
# It works only when the installer wrote both halves, and a missing half shows
# no error at install time: PHP just sees no FOG_SEND_HEADER and refuses.
#
#   nginx   every PHP location passes FOG_SEND_HEADER and FOG_SEND_ROOT, and
#           every server block has the `internal` /fog-internal-images/
#           location. An X-Accel-Redirect stays in the server block that ran
#           PHP, so a block without the location answers 404.
#   Apache  every <VirtualHost> has the <IfModule xsendfile_module> block,
#           and Debian/Ubuntu runs `a2enmod xsendfile`.
#   packages  an Apache install lists the module package, on a fresh install
#           and on an upgrade that reuses a saved FOG_packages. An nginx
#           install does not.
#
# The vhosts are RENDERED: the real `case ${WEB_server_engine}` block of
# createSSLCA is extracted from functions.sh and run against stubs for the web
# server binaries, so the assertions read the config an install writes, not
# the source text. The package lists come from the real listPackages().
#
# No install, no network, no root.
#
# Exit status 0 = pass, 1 = fail.

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
REPO="$(cd "$HERE/.." && pwd)"
FUNCS="$REPO/lib/common/functions.sh"

[[ -f $FUNCS ]] || { echo "ERROR: $FUNCS not found" >&2; exit 1; }

WORK="$(mktemp -d)"
trap 'rm -rf "$WORK"' EXIT
PASS=0; FAIL=0
ok()    { PASS=$((PASS + 1)); printf '  ok    %s\n' "$1"; }
bad()   { FAIL=$((FAIL + 1)); printf '  FAIL  %s\n' "$1"; }
is()    { [[ $1 == "$2" ]] && ok "$3" || bad "$3 (expected '$2', got '$1')"; }
has()   { [[ " $1 " == *" $2 "* ]] && ok "$3" || bad "$3 (not in '$1')"; }
hasnt() { [[ " $1 " != *" $2 "* ]] && ok "$3" || bad "$3 (unexpectedly in '$1')"; }

# shellcheck source=/dev/null
. "$FUNCS" >/dev/null 2>&1

# The vhost writer, as createSSLCA runs it.
engine_block=$(sed -n '/^    case \${WEB_server_engine} in$/,/^    esac$/p' "$FUNCS")
[[ -n $engine_block ]] || { echo "ERROR: could not extract the vhost writer from createSSLCA" >&2; exit 1; }

# Stubs for everything outside the config text.
dots() { :; }
errorStat() { :; }
diffconfig() { :; }
linkIfAbsent() { :; }
ip() { :; }
nginx() {
    case $1 in
        -v) echo "nginx version: nginx/1.26.2" >&2 ;;
        -V) echo "configure arguments: --with-http_v2_module" >&2 ;;
    esac
    return 0
}
a2enmod() { echo "$*" >> "$WORK/a2enmod.calls"; }
a2ensite() { :; }
a2dissite() { :; }
apache2ctl() { return 0; }
_pkiZoneDir() { echo "$WORK/pki/$1"; }
mkdir -p "$WORK/pki/web" "$WORK/logs/error_logs"
: > "$WORK/pki/web/dhparam.pem"

# render <engine> <redirect yes|no> <os id> <store path>
# Writes the vhost to $WORK/out/<engine>-<redirect>.conf and, for nginx, the
# shared PHP location to $WORK/out/php.loc.
render() {
    local WEB_server_engine="$1" WEB_https_redirect="$2" FOG_os_id="$3" STORAGE_image_share_path="$4"
    local out="$WORK/out"
    rm -rf "$out"; mkdir -p "$out"
    local etcconf="$out/fog.conf" phploc="$out/php.loc"
    local novhost="" timestamp="1700000000" OSVersion=24
    local fogprogramdir="/opt/fog" WEB_root="/fog/" webrootre="/fog/" webrootbare="fog"
    local WEB_docroot="/var/www/html/" webdirdest="/var/www/html/fog/"
    local BOOT_url_proto="http" NET_fog_server_ip="10.0.0.5" PKI_san_ip_addresses="10.0.0.5"
    local vhostname="fog.example.org" vhostaliases=" 10.0.0.5"
    local PKI_web_vhost_cert="/etc/fog/web.pem" PKI_web_vhost_key="/etc/fog/web.key"
    local PKI_web_chain_file="" sslfullchain="" PKI_agent_ca_bundle=""
    local workingdir="$WORK/logs" version="test" error_log="$WORK/logs/error.log"
    : > "$WORK/a2enmod.calls"
    _render_eval > "$out/render.log" 2>&1
    RENDERED="$(cat "$etcconf")"
    PHPLOC="$(cat "$phploc" 2>/dev/null)"
}
# A function, so the block's `local` lines are legal.
_render_eval() { eval "$engine_block"; }

# count <text> <fixed string>
count() { grep -cF -- "$2" <<< "$1"; }

# Splits a rendered nginx config into its top-level server blocks, one file
# each, and echoes the count.
nginx_blocks() {
    rm -f "$WORK"/blk.*
    awk -v dir="$WORK" '
        /^server \{/ { n++; f = dir "/blk." n }
        n { print > f }
        END { print n + 0 }
    ' <<< "$1"
}

for redirect in no yes; do
    echo "== nginx, redirect=$redirect =="
    render nginx "$redirect" 1 /images
    php="$RENDERED"$'\n'"$PHPLOC"
    nb=$(nginx_blocks "$RENDERED")
    is "$nb" "2" "nginx/$redirect: two server blocks are written (:80 and :443)"
    for i in $(seq 1 "$nb"); do
        blk=$(cat "$WORK/blk.$i")
        listen=$(grep -m1 -oE 'listen [^;]*' <<< "$blk")
        is "$(count "$blk" 'location ^~ /fog-internal-images/ {')" "1" \
            "nginx/$redirect: '$listen' has the internal image location once"
        internal=$(sed -n '/location ^~ \/fog-internal-images\/ {/,/}/p' <<< "$blk")
        is "$(count "$internal" '        internal;')" "1" "nginx/$redirect: '$listen' location is internal"
        is "$(count "$internal" '        alias /images/;')" "1" "nginx/$redirect: '$listen' location aliases the store"
    done
    # Every PHP location the installer writes goes through emitNginxPhpBody,
    # so every fastcgi_pass must carry both values.
    passes=$(count "$php" 'fastcgi_pass 127.0.0.1:9000;')
    [[ $passes -ge 1 ]] && ok "nginx/$redirect: there are PHP locations ($passes)" \
        || bad "nginx/$redirect: no PHP location rendered"
    is "$(count "$php" 'fastcgi_param FOG_SEND_HEADER X-Accel-Redirect;')" "$passes" \
        "nginx/$redirect: every PHP location passes FOG_SEND_HEADER"
    is "$(count "$php" 'fastcgi_param FOG_SEND_ROOT /images;')" "$passes" \
        "nginx/$redirect: every PHP location passes FOG_SEND_ROOT"
    # Two locations: service/content.php (its own 40m body cap, #3028) and
    # the generic \.php$ one.
    is "$(count "$PHPLOC" 'fastcgi_param FOG_SEND_HEADER X-Accel-Redirect;')" "2" \
        "nginx/$redirect: the shared php.loc passes FOG_SEND_HEADER"
    is "$(count "$PHPLOC" 'client_max_body_size 40m;')" "1" \
        "nginx/$redirect: only the content.php location carries the 40m body cap"
    # nginx cuts a FastCGI reply at 60 s, and the schema POST runs longer.
    is "$(count "$php" 'fastcgi_read_timeout 600;')" "$passes" \
        "nginx/$redirect: every PHP location waits up to 600 s for PHP"
    # No distro ships /var/lib/nginx/html/50x.html, so error_page turned a
    # 504 into a 404 and hid the real status.
    is "$(count "$RENDERED" 'error_page')" "0" "nginx/$redirect: no error_page (it hid a 504 as a 404)"
    is "$(count "$RENDERED" '50x')" "0" "nginx/$redirect: no 50x.html reference"
done

echo "== nginx, the store path is normalized =="
render nginx no 1 /images/
has "$(grep -F 'fastcgi_param FOG_SEND_ROOT' <<< "$PHPLOC")" "/images;" "a trailing slash is dropped from FOG_SEND_ROOT"
is "$(count "$RENDERED" 'alias /images/;')" "2" "a trailing slash is not doubled in the alias"
render nginx no 1 ""
is "$(count "$RENDERED$PHPLOC" 'FOG_SEND')" "0" "no store path: no send values (nginx would reject an empty fastcgi_param)"
is "$(count "$RENDERED" 'fog-internal-images')" "0" "no store path: no internal location"
render nginx no 1 /
is "$(count "$RENDERED$PHPLOC" 'FOG_SEND')" "0" "a store of /: no send values"
is "$(count "$RENDERED" 'fog-internal-images')" "0" "a store of /: the filesystem is not aliased"

for redirect in no yes; do
    for osid in 1 2; do
        echo "== Apache, redirect=$redirect, os id $osid =="
        render apache2 "$redirect" "$osid" /images
        vh=$(count "$RENDERED" '<VirtualHost')
        is "$vh" "2" "apache/$redirect/$osid: two vhosts are written (:80 and :443)"
        # Each vhost, from its opening tag to its closing one.
        for i in $(seq 1 "$vh"); do
            blk=$(awk -v want="$i" '/^<VirtualHost/ { n++ } n == want { print } /^<\/VirtualHost>/ && n == want { exit }' <<< "$RENDERED")
            tag=$(head -1 <<< "$blk")
            sendblk=$(sed -n '/<IfModule xsendfile_module>/,/<\/IfModule>/p' <<< "$blk")
            is "$(count "$blk" '<IfModule xsendfile_module>')" "1" "apache/$redirect/$osid: $tag has the xsendfile block once"
            is "$(count "$sendblk" '        XSendFile On')" "1" "apache/$redirect/$osid: $tag turns XSendFile on"
            is "$(count "$sendblk" '        XSendFilePath /images')" "1" "apache/$redirect/$osid: $tag allows the store"
            is "$(count "$sendblk" '        SetEnv FOG_SEND_HEADER X-Sendfile')" "1" "apache/$redirect/$osid: $tag sets FOG_SEND_HEADER"
            is "$(count "$sendblk" '        SetEnv FOG_SEND_ROOT /images')" "1" "apache/$redirect/$osid: $tag sets FOG_SEND_ROOT"
            is "$(count "$sendblk" '    </IfModule>')" "1" "apache/$redirect/$osid: $tag closes the guard"
            # The 40 MiB cap of a capture upload (#3028) is on the content.php
            # URL only, not on the vhost.
            capblk=$(sed -n '/<LocationMatch "\^.*service\/content\\.php\$">/,/<\/LocationMatch>/p' <<< "$blk")
            is "$(count "$capblk" '        LimitRequestBody 41943040')" "1" "apache/$redirect/$osid: $tag caps content.php at 40 MiB"
            is "$(count "$blk" 'LimitRequestBody 41943040')" "1" "apache/$redirect/$osid: $tag has the 40 MiB cap once"
        done
        a2=$(cat "$WORK/a2enmod.calls")
        if [[ $osid == 2 ]]; then
            grep -qx xsendfile <<< "$a2" && ok "apache/$redirect/$osid: Debian/Ubuntu enables the module" \
                || bad "apache/$redirect/$osid: Debian/Ubuntu never runs 'a2enmod xsendfile'"
        else
            is "$a2" "" "apache/$redirect/$osid: no a2enmod off Debian/Ubuntu"
        fi
    done
done
render apache2 no 2 ""
is "$(count "$RENDERED" 'xsendfile')" "0" "apache: no store path, no xsendfile block"

echo "== packages: the real listPackages() =="
# list <fogsettings or ''> <release name> <engine for a fresh install>
# A saved .fogsettings is the upgrade: listPackages reuses its FOG_packages.
# No .fogsettings is a fresh install: the distro config.sh list is used.
list() {
    (
        cd "$REPO/bin" || exit 1
        # lib/redhat/config.sh exits when it finds no dnf or yum, and the CI
        # runner is Ubuntu. A no-op dnf on PATH lets the Red Hat cases run
        # anywhere; listPackages only reads the lists, it never calls it.
        PATH="$WORK/fakebin:$PATH"
        listPackages=1
        error_log="$WORK/list.err"
        fogprogramdir="$WORK/opt"
        fogpriorconfig="${1:-$WORK/no-such-fogsettings}"
        linuxReleaseName_lower="$2"
        OSVersion=24
        [[ -n $3 ]] && WEB_server_engine="$3"
        listPackages 2>/dev/null
    )
}
mkdir -p "$WORK/fakebin"
printf '#!/bin/sh\nexit 0\n' > "$WORK/fakebin/dnf"
chmod +x "$WORK/fakebin/dnf"
saved() {  # saved <os id> <engine> <packages>
    printf "FOG_os_id='%s'\nWEB_server_engine='%s'\nFOG_packages='%s'\n" "$1" "$2" "$3" > "$WORK/fogsettings"
    echo "$WORK/fogsettings"
}

has   "$(list '' ubuntu '')" "libapache2-mod-xsendfile" "fresh Ubuntu (Apache by default): libapache2-mod-xsendfile"
hasnt "$(list '' ubuntu nginx)" "libapache2-mod-xsendfile" "fresh Ubuntu on nginx: no module package"
has   "$(list '' fedora '')" "mod_xsendfile" "fresh Fedora (httpd by default): mod_xsendfile"
has   "$(list '' rocky '')" "mod_xsendfile" "fresh Rocky (httpd, EPEL): mod_xsendfile"
hasnt "$(list '' fedora nginx)" "mod_xsendfile" "fresh Fedora on nginx: no module package"
has   "$(list '' mageia '')" "apache-mod_xsendfile" "fresh Mageia: apache-mod_xsendfile"

up=$(list "$(saved 2 apache2 'apache2 php-fpm curl')" ubuntu '')
has   "$up" "libapache2-mod-xsendfile" "Ubuntu upgrade, saved list without it: added"
up=$(list "$(saved 1 httpd 'httpd php-fpm curl')" rocky '')
has   "$up" "mod_xsendfile" "Rocky upgrade, saved list without it: added"
up=$(list "$(saved 1 nginx 'nginx php-fpm curl')" fedora '')
hasnt "$up" "mod_xsendfile" "Fedora nginx upgrade: not added"
up=$(list "$(saved 1 nginx 'nginx php-fpm mod_xsendfile curl')" fedora '')
hasnt "$up" "mod_xsendfile" "Fedora nginx upgrade: a copy an earlier Apache install saved is dropped"
up=$(list "$(saved 2 apache2 'apache2 libapache2-mod-xsendfile curl')" ubuntu '')
is "$(tr ' ' '\n' <<< "$up" | grep -cx libapache2-mod-xsendfile)" "1" "Ubuntu upgrade, already saved: listed once"
up=$(list "$(saved 4 nginx 'nginx php-fpm curl')" arch '')
hasnt "$up" "xsendfile" "Arch: no module package"

echo "== packages: installPackages adds it on every run =="
# listPackages above proves the helper's rule end to end. installPackages is
# the function an install runs, and it is too entangled with the package
# manager to drive here, so pin that it calls the same helper.
calls=$(grep -nE '^[[:space:]]+_addSendFilePackage[[:space:]]*$' "$FUNCS" | cut -d: -f1)
owners=""
for line in $calls; do
    owners+="$(head -n "$line" "$FUNCS" | grep -E '^[A-Za-z_][A-Za-z0-9_]*\(\) *\{' | tail -1 | cut -d'(' -f1) "
done
is "$owners" "listPackages installPackages " "the helper is called by listPackages and installPackages"

echo "== additional storage pools =="
SVC_user=$(id -un)
plan=$'42\t/second pool\n39\t/third'
printf '/admin *(ro,fsid=2)\n' > "$WORK/admin.exports"
renderStoragePoolExports "$plan" "$WORK/pools.exports" "$WORK/admin.exports" > "$WORK/pools.exports.new"
mv "$WORK/pools.exports.new" "$WORK/pools.exports"
is "$(grep -cF '/second\040pool *(ro,' "$WORK/pools.exports")" 1 'pool root is a readable export'
is "$(grep -cF '/second\040pool/dev *(rw,' "$WORK/pools.exports")" 1 'dev is a writable export'
is "$(grep -cF 'fsid=3)' "$WORK/pools.exports")" 1 'new ID leaves the admin export ID alone'
renderStoragePoolExports "$plan" "$WORK/pools.exports" "$WORK/admin.exports" > "$WORK/pools.exports.new"
cmp -s "$WORK/pools.exports" "$WORK/pools.exports.new" && ok 'repeat provisioning preserves IDs' || bad 'repeat provisioning changed IDs'
printf '"/second pool/dev" *(rw,fsid=12)\n' >> "$WORK/admin.exports"
if renderStoragePoolExports "$plan" "$WORK/pools.exports" "$WORK/admin.exports" > "$WORK/conflict" 2>/dev/null; then
    bad 'the installer accepted a duplicate admin export'
else
    ok 'the existing admin export prevents duplicate provisioning'
fi
printf '%s\n' '/second\040pool/dev *(rw,fsid=12)' > "$WORK/escaped-admin.exports"
if renderStoragePoolExports "$plan" "$WORK/pools.exports" "$WORK/escaped-admin.exports" > "$WORK/conflict" 2>/dev/null; then
    bad 'the installer accepted a duplicate escaped admin export'
else
    ok 'an escaped admin export prevents duplicate provisioning'
fi
# A plan line that is not "<id><TAB><absolute path>" must never render. An
# empty path would otherwise export "/dev" read-write.
for badplan in $'7' $'7\t' $'x\t/pool' $'0\t/pool' $'7\trelative' $'7\t/' $'7\t/a/../etc' $'7\t/a/./b' $'7\t/a"b' 'FOG: a stray line'; do
    if renderStoragePoolExports "$badplan" "$WORK/none.exports" > "$WORK/bad.exports" 2>/dev/null; then
        bad "a malformed plan line rendered an export: $(printf '%q' "$badplan")"
    else
        ok "a malformed plan line is refused: $(printf '%q' "$badplan")"
    fi
    if renderStoragePoolSend "$badplan" "$WORK/bad-loc" "$WORK/bad-php" "$WORK/bad-apache"; then
        bad "a malformed plan line rendered a send entry: $(printf '%q' "$badplan")"
    else
        ok "a malformed plan line renders no send entry: $(printf '%q' "$badplan")"
    fi
done
renderStoragePoolSend "$plan" "$WORK/locations" "$WORK/params" "$WORK/apache"
has "$(cat "$WORK/locations")" 'location ^~ /fog-internal-images-42/' 'nginx pool location'
is "$(grep -cF 'alias "/second pool/";' "$WORK/locations")" 1 'nginx quoted pool root'
is "$(grep -cF 'FOG_SEND_POOLS 42:' "$WORK/params")" 1 'the PHP allowlist matches the generated pool location'
is "$(grep -cF 'XSendFilePath "/second pool"' "$WORK/apache")" 1 'Apache pool root'

(
    mkdir "$WORK/activation" "$WORK/activation/exports.d"
    nfsconfig="$WORK/activation/admin.exports"
    nfsfogexports="$WORK/activation/exports.d/fog.exports"
    error_log="$WORK/activation/error.log"
    WEB_server_engine=nginx
    novhost=no
    echo '/legacy *(ro,fsid=0)' > "$nfsconfig"
    _reloadStoragePoolWeb() { return 0; }
    exportfs() { return 0; }
    nginx() { return 0; }
    _asSvc() { "$@"; }
    mkdir -p "$WORK/activation/pool/dev" "$WORK/activation/replacement/dev"
    printf 'existing marker\n' > "$WORK/activation/pool/.mntcheck"
    activationPlan=$(printf '42\t%s' "$WORK/activation/pool")
    configureStoragePools "$activationPlan" "$WORK/activation/web" || exit 1
    [[ $(cat "$WORK/activation/pool/.mntcheck") == 'existing marker' ]] || exit 1
    [[ -f $WORK/activation/pool/dev/.mntcheck ]] || exit 1
    cp "$WORK/activation/exports.d/fog-pools.exports" "$WORK/previous-pools"
    cp "$WORK/activation/web/fog-pools-nginx-location.conf" "$WORK/previous-locations"
    replacementPlan=$(printf '77\t%s' "$WORK/activation/replacement")
    nginx() { return 1; }
    if configureStoragePools "$replacementPlan" "$WORK/activation/web"; then exit 1; fi
    [[ -f $WORK/activation/replacement/.mntcheck && -f $WORK/activation/replacement/dev/.mntcheck ]] || exit 1
    cmp -s "$WORK/previous-pools" "$WORK/activation/exports.d/fog-pools.exports" &&
        cmp -s "$WORK/previous-locations" "$WORK/activation/web/fog-pools-nginx-location.conf" &&
        [[ $(cat "$nfsconfig") == '/legacy *(ro,fsid=0)' ]]
) && ok 'a rejected web config restores the prior managed exports and send entries' || bad 'rejected web configuration did not roll back'

(
    mkdir -p "$WORK/no-marker/pool/dev"
    printf 'unchanged\n' > "$WORK/no-marker/original"
    ln -s "$WORK/no-marker/original" "$WORK/no-marker/pool/.mntcheck"
    error_log="$WORK/no-marker/error.log"
    nfsconfig="$WORK/no-marker/nfsconfig"
    nfsfogexports="$WORK/no-marker/fog.exports"
    WEB_server_engine=nginx
    novhost=no
    _asSvc() { "$@"; }
    exportfs() { touch "$WORK/no-marker/exported"; }
    localPlan=$(printf '42\t%s' "$WORK/no-marker/pool")
    ! configureStoragePools "$localPlan" "$WORK/no-marker/web" &&
        [[ $(cat "$WORK/no-marker/original") == 'unchanged' && ! -e $WORK/no-marker/exported &&
            ! -e $WORK/no-marker/fog-pools.exports ]] &&
        grep -qF "$WORK/no-marker/pool/.mntcheck: it is a symbolic link" "$error_log"
) && ok 'a symlink cannot stand in for the FOS marker or activate the pool, and the log says why' || bad 'a symlink marker changed or activated the pool, or the log does not say why'
(
    mkdir -p "$WORK/dir-marker/pool/dev" "$WORK/dir-marker/pool/.mntcheck"
    error_log="$WORK/dir-marker/error.log"
    _asSvc() { "$@"; }
    ! _prepareStoragePoolMountChecks "$(printf '42\t%s' "$WORK/dir-marker/pool")" >> "$error_log" 2>&1 &&
        grep -qF "$WORK/dir-marker/pool/.mntcheck: it is not a regular file" "$error_log"
) && ok 'a marker that is not a regular file is refused, and the log says why' || bad 'the log does not say why a non-file marker was refused'
(
    # No dev directory, so the second marker cannot be created (even by root).
    mkdir -p "$WORK/no-dev/pool"
    error_log="$WORK/no-dev/error.log"
    _asSvc() { "$@"; }
    ! _prepareStoragePoolMountChecks "$(printf '42\t%s' "$WORK/no-dev/pool")" >> "$error_log" 2>&1 &&
        grep -qF "Could not create storage pool mount marker $WORK/no-dev/pool/dev/.mntcheck" "$error_log"
) && ok 'a marker that cannot be created is refused, and the log names it' || bad 'the log does not name a marker that could not be created'
(
    _runMaintenanceScript() { echo 'simulated UUID mismatch'; return 1; }
    configureNFS() { touch "$WORK/legacy-export"; }
    configureStoragePools() { touch "$WORK/unsafe-reexport"; }
    updateStorageNodeCredentials() { touch "$WORK/credentials"; }
    error_log="$WORK/mount-mismatch.log"
    STORAGE_rebuild_nfs_exports=yes
    configureNFS && configureAdditionalStoragePools && updateStorageNodeCredentials &&
        [[ -e $WORK/legacy-export && -e $WORK/credentials && ! -e $WORK/unsafe-reexport ]] &&
        grep -q 'UUID mismatch' "$error_log"
) && ok 'a UUID mismatch preserves legacy exports and installer continuation' || bad 'a UUID mismatch did not isolate the additional pools'
(
    STORAGE_rebuild_nfs_exports=yes
    nfsfogexports="$WORK/withdrawn.exports"
    printf '%s\n' '# Written by the FOG installer for additional storage pools.' > "$WORK/withdrawn-pools.exports"
    error_log="$WORK/plan-failure.log"
    : > "$error_log"
    suspendManagedStoragePoolExports
    _runMaintenanceScript() { echo 'simulated plan failure'; return 1; }
    output=$(configureAdditionalStoragePools) && [[ $output == *'exports were withdrawn'* &&
        $output == *'/images export is unaffected'* && $output == *'run the installer again'* &&
        $output == *'simulated plan failure'* ]] &&
        grep -q 'exports were withdrawn' "$error_log" && grep -q 'run the installer again' "$error_log"
) && ok 'an auto-mode plan failure after a set-aside says the pool exports were withdrawn' || bad 'the auto-mode plan failure warning is wrong'
(
    STORAGE_rebuild_nfs_exports=yes
    nfsfogexports="$WORK/fresh.exports"
    error_log="$WORK/plan-failure-fresh.log"
    : > "$error_log"
    suspendManagedStoragePoolExports
    _runMaintenanceScript() { echo 'not local'; return 1; }
    output=$(configureAdditionalStoragePools) && [[ $output == *'provisioning skipped'* && $output != *'withdrawn'* ]] &&
        ! grep -q 'withdrawn' "$error_log"
) && ok 'an auto-mode plan failure with no earlier pool file keeps the skipped warning' || bad 'a fresh auto-mode plan failure claims a withdrawal'
(
    STORAGE_rebuild_nfs_exports=yes
    nfsfogexports="$WORK/admin.exports"
    printf '%s\n' '# administrator managed' > "$WORK/admin-pools.exports"
    error_log="$WORK/plan-failure-admin.log"
    : > "$error_log"
    suspendManagedStoragePoolExports
    _runMaintenanceScript() { echo 'simulated plan failure'; return 1; }
    output=$(configureAdditionalStoragePools) && [[ $output == *'provisioning skipped'* && $output != *'withdrawn'* ]]
) && ok 'an admin-owned pool file is not moved and no withdrawal is claimed' || bad 'an admin-owned pool file produced a withdrawal claim'
(
    STORAGE_rebuild_nfs_exports=yes
    nfsfogexports="$WORK/mvfail.exports"
    printf '%s\n' '# Written by the FOG installer for additional storage pools.' > "$WORK/mvfail-pools.exports"
    printf '%s\n' '# Written by the FOG installer for additional storage pools.' > "$WORK/mvfail-pools.exports.inactive"
    mv() { return 1; }
    error_log="$WORK/plan-failure-mvfail.log"
    : > "$error_log"
    setaside=$(suspendManagedStoragePoolExports)
    _runMaintenanceScript() { echo 'simulated plan failure'; return 1; }
    output=$(configureAdditionalStoragePools) && [[ $setaside == *'could not set aside'* &&
        $output == *'provisioning skipped'* && $output != *'withdrawn'* ]]
) && ok 'a failed set-aside keeps its warning and claims no withdrawal' || bad 'a failed set-aside claimed a withdrawal'
(
    STORAGE_rebuild_nfs_exports=no
    _runMaintenanceScript() { echo 'simulated plan failure'; return 1; }
    error_log="$WORK/plan-failure-manual.log"
    : > "$error_log"
    output=$(configureAdditionalStoragePools) && [[ $output == *'provisioning skipped'* && $output != *'withdrawn'* ]]
) && ok 'a manual-mode plan failure keeps the skipped warning' || bad 'the manual-mode plan failure warning is wrong'
(
    STORAGE_rebuild_nfs_exports=yes
    # Own paths, so the withdrawn check never reads pool files from the cwd.
    nfsfogexports="$WORK/applyok.exports"
    error_log="$WORK/apply-ok.log"
    : > "$error_log"
    _runMaintenanceScript() { printf '42\t/new-pool\n'; }
    configureStoragePools() { return 1; }
    output=$(configureAdditionalStoragePools) && [[ $output == *'provisioning failed'* && $output != *'withdrawn'* ]]
) && ok 'a pool apply failure is reported and returns success to the installer' || bad 'a pool failure stopped installer continuation'
(
    STORAGE_rebuild_nfs_exports=yes
    nfsfogexports="$WORK/applyfail.exports"
    printf '%s\n' '# Written by the FOG installer for additional storage pools.' > "$WORK/applyfail-pools.exports"
    error_log="$WORK/apply-failure.log"
    : > "$error_log"
    suspendManagedStoragePoolExports
    _runMaintenanceScript() { printf '42\t/new-pool\n'; }
    configureStoragePools() { return 1; }
    output=$(configureAdditionalStoragePools) && [[ $output == *'exports were withdrawn'* &&
        $output == *'/images export is unaffected'* && $output == *"See $error_log"* ]]
) && ok 'a pool apply failure after a set-aside says the pool exports were withdrawn' || bad 'the apply failure warning does not say withdrawn'
(
    STORAGE_rebuild_nfs_exports=no
    nfsfogexports="$WORK/manual.exports"
    printf '%s\n' '# administrator managed' > "$WORK/manual-pools.exports"
    _runMaintenanceScript() {
        [[ $* == *'--mode=manual'* ]] || return 1
        printf '42\t/second pool\n39\t/third\n'
    }
    configureStoragePools() { touch "$WORK/unsafe-manual-export"; }
    output=$(configureAdditionalStoragePools) &&
        [[ $output == *'/second\ pool'*'/third'* && $output != *$'\n'* && ! -e $WORK/unsafe-manual-export ]] &&
        [[ $(cat "$WORK/manual-pools.exports") == '# administrator managed' ]]
) && ok 'manual exports are preserved and additional roots are listed in one line' || bad 'manual export preference was not respected'
(
    STORAGE_rebuild_nfs_exports=yes
    nfsfogexports="$WORK/ordered.exports"
    error_log="$WORK/ordered.log"
    cp "$WORK/pools.exports" "$WORK/ordered-pools.exports"
    suspendManagedStoragePoolExports && [[ ! -e $WORK/ordered-pools.exports ]] &&
        cmp -s "$WORK/pools.exports" "$WORK/ordered-pools.exports.inactive"
) && ok 'the legacy restart cannot activate an unverified managed pool' || bad 'the previous pool file was exposed to the legacy restart'

installSource=$(cat "$REPO/bin/installfog.sh")
originalOrder=$(grep -E '^[[:space:]]+(configureNFS|configureFirewall|configureAdditionalStoragePools)[[:space:]]*$' <<< "$installSource" | awk '{$1=$1; print}')
is "$originalOrder" $'configureNFS\nconfigureFirewall\nconfigureAdditionalStoragePools\nconfigureNFS\nconfigureFirewall\nconfigureAdditionalStoragePools' 'both installer roles keep their native NFS order'

printf '\n%d passed, %d failed\n' "$PASS" "$FAIL"
[[ $FAIL -eq 0 ]] || exit 1
exit 0
