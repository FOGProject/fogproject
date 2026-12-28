#!/bin/bash
#
# Guards #2564: an nginx install requests no package that is Apache or pulls
# it in.
#
#   tests/nginx-no-apache-packages.test.sh
#
# On Debian 13 with WEB_server_engine=nginx, apt installed apache2 and
# libapache2-mod-php8.4 beside nginx. The Debian/Ubuntu list names "php", a
# metapackage whose php8.x depends on "libapache2-mod-php8.x | php8.x-fpm |
# php8.x-cgi", and apt takes the first alternative. Fedora/RHEL "php" is
# mod_php and requires httpd, and so does mod_ssl. Arch added "apache"
# whatever the engine.
#
#   fresh    the distro config.sh list, on nginx, has none of these names
#   upgrade  a saved FOG_packages (an Apache install switched to nginx) has
#            them dropped
#   Apache   an Apache install keeps every one of them, and a rerun on Apache
#            over a list an nginx install saved gets them back and drops nginx
#
# The package lists come from the real listPackages(), which runs the same
# _apachePackagesForEngine helper installPackages runs.
#
# No install, no network, no root.
#
# Exit status 0 = pass, 1 = fail.

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
REPO="$(cd "$HERE/.." && pwd)"
FUNCS="$REPO/lib/common/functions.sh"

[[ -f $FUNCS ]] || { echo "ERROR: $FUNCS not found" >&2; exit 1; }

WORK="$(mktemp -d)" || exit 1
trap 'rm -rf "$WORK"' EXIT
PASS=0; FAIL=0
ok()    { PASS=$((PASS + 1)); printf '  ok    %s\n' "$1"; }
bad()   { FAIL=$((FAIL + 1)); printf '  FAIL  %s\n' "$1"; }
is()    { [[ $1 == "$2" ]] && ok "$3" || bad "$3 (expected '$2', got '$1')"; }
has()   { [[ " $1 " == *" $2 "* ]] && ok "$3" || bad "$3 (not in '$1')"; }
hasnt() { [[ " $1 " != *" $2 "* ]] && ok "$3" || bad "$3 (unexpectedly in '$1')"; }

# shellcheck source=/dev/null
. "$FUNCS" >/dev/null 2>&1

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

echo "== fresh nginx install: no Apache =="
for rel in ubuntu debian; do
    out=$(list '' "$rel" nginx)
    has   "$out" "nginx" "$rel nginx: nginx is listed"
    has   "$out" "php-fpm" "$rel nginx: php-fpm is listed"
    has   "$out" "php-cli" "$rel nginx: php-cli is listed (it provides /usr/bin/php)"
    hasnt "$out" "php" "$rel nginx: no php metapackage (its php8.x pulls libapache2-mod-php)"
    hasnt "$out" "apache2" "$rel nginx: no apache2"
    hasnt "$out" "libapache2-mod-php" "$rel nginx: no libapache2-mod-php"
done
for rel in fedora rocky; do
    out=$(list '' "$rel" nginx)
    has   "$out" "nginx" "$rel nginx: nginx is listed"
    has   "$out" "php-fpm" "$rel nginx: php-fpm is listed"
    has   "$out" "php-cli" "$rel nginx: php-cli is listed"
    hasnt "$out" "php" "$rel nginx: no php (mod_php, requires httpd)"
    hasnt "$out" "mod_ssl" "$rel nginx: no mod_ssl (requires httpd)"
    hasnt "$out" "httpd" "$rel nginx: no httpd"
done
out=$(list '' arch nginx)
has   "$out" "nginx" "arch nginx: nginx is listed"
has   "$out" "php" "arch nginx: php is kept (it is the interpreter on Arch, no Apache)"
hasnt "$out" "apache" "arch nginx: no apache"

echo "== upgrade to nginx from a list an Apache install saved =="
out=$(list "$(saved 2 nginx 'apache2 libapache2-mod-php libapache2-mod-fastcgi php php-fpm php-cli curl')" debian '')
for p in apache2 libapache2-mod-php libapache2-mod-fastcgi php; do
    hasnt "$out" "$p" "Debian saved list on nginx: $p dropped"
done
has "$out" "php-fpm" "Debian saved list on nginx: php-fpm kept"
has "$out" "curl" "Debian saved list on nginx: an unrelated package kept"
out=$(list "$(saved 1 nginx 'httpd mod_ssl php php-fpm php-cli curl')" rocky '')
for p in httpd mod_ssl php; do
    hasnt "$out" "$p" "Rocky saved list on nginx: $p dropped"
done
has "$out" "php-fpm" "Rocky saved list on nginx: php-fpm kept"
out=$(list "$(saved 4 nginx 'apache php php-fpm curl')" arch '')
hasnt "$out" "apache" "Arch saved list on nginx: apache dropped"
has   "$out" "php" "Arch saved list on nginx: php kept"

echo "== Apache installs keep their packages =="
out=$(list '' debian '')
for p in apache2 libapache2-mod-php php; do
    has "$out" "$p" "fresh Debian (Apache by default): $p listed"
done
out=$(list '' rocky '')
for p in httpd mod_ssl php; do
    has "$out" "$p" "fresh Rocky (httpd by default): $p listed"
done
has "$(list '' arch '')" "apache" "fresh Arch (httpd by default): apache listed"
out=$(list "$(saved 2 apache2 'apache2 libapache2-mod-php php php-fpm curl')" debian '')
has "$out" "libapache2-mod-php" "Debian Apache upgrade: libapache2-mod-php kept"
has "$out" "php" "Debian Apache upgrade: php kept"

echo "== an Apache rerun over a list an nginx install saved =="
# config.sh builds a fresh list only when the saved one is empty, so an
# Apache rerun reuses the nginx list. Without mod_ssl Apache cannot load the
# 443 vhost.
nginxsaved=$(list '' rocky nginx)
out=$(list "$(saved 1 httpd "$nginxsaved")" rocky '')
for p in httpd mod_ssl php; do
    has "$out" "$p" "Rocky nginx list, httpd rerun: $p listed"
done
nginxsaved=$(list '' debian nginx)
out=$(list "$(saved 2 apache2 "$nginxsaved")" debian '')
for p in apache2 libapache2-mod-php php; do
    has "$out" "$p" "Debian nginx list, apache2 rerun: $p listed"
done
nginxsaved=$(list '' arch nginx)
has "$(list "$(saved 4 httpd "$nginxsaved")" arch '')" "apache" "Arch nginx list, httpd rerun: apache listed"
# The mirror image: the nginx the saved list carries is not installed beside
# Apache. php-fpm stays, because FOG's Apache runs PHP through it.
for c in "1 httpd rocky" "2 apache2 debian" "4 httpd arch"; do
    read -r osid engine rel <<< "$c"
    nginxsaved=$(list '' "$rel" nginx)
    has "$nginxsaved" "nginx" "$rel nginx list: nginx saved (the case below is real)"
    out=$(list "$(saved "$osid" "$engine" "$nginxsaved")" "$rel" '')
    hasnt "$out" "nginx" "$rel nginx list, $engine rerun: nginx dropped"
    has   "$out" "php-fpm" "$rel nginx list, $engine rerun: php-fpm kept"
done
out=$(list "$(saved 1 httpd 'httpd mod_ssl php php-fpm curl')" rocky '')
is "$(tr ' ' '\n' <<< "$out" | grep -cx mod_ssl)" "1" "Rocky Apache upgrade, already saved: mod_ssl listed once"
has "$(list '' mageia '')" "apache-mod_ssl" "Mageia keeps its own names"
hasnt "$(list '' mageia '')" "mod_ssl" "Mageia gets no RHEL mod_ssl name"

echo "== installPackages runs the same helper =="
# listPackages above proves the helper's rule end to end. installPackages is
# the function an install runs, and it is too entangled with the package
# manager to drive here, so pin that it calls the same helper.
calls=$(grep -nE '^[[:space:]]+_apachePackagesForEngine[[:space:]]*$' "$FUNCS" | cut -d: -f1)
owners=""
for line in $calls; do
    owners+="$(head -n "$line" "$FUNCS" | grep -E '^[A-Za-z_][A-Za-z0-9_]*\(\) *\{' | tail -1 | cut -d'(' -f1) "
done
is "$owners" "listPackages installPackages " "the helper is called by listPackages and installPackages"

printf '\n%d passed, %d failed\n' "$PASS" "$FAIL"
[[ $FAIL -eq 0 ]] || exit 1
exit 0
