#!/bin/bash
#
# Guards the HTTP->HTTPS redirect's exclusion list in both generated vhosts.
#
#   tests/vhost-netboot-exclusion.test.sh
#
# When ${WEB_url_proto} is https and ${BOOT_url_proto} is http, the :80 vhost redirects
# everything to HTTPS -- except the paths iPXE itself fetches, because iPXE
# validates TLS strictly, has no --insecure, and cannot chain a private CA. A
# path that falls through to the redirect does not fail visibly on the server;
# it fails at a PXE-booting machine, as a boot that stops, with nothing in the
# web server's log to say why.
#
# What this checks and what it does not: it asserts on the GENERATOR in
# lib/common/functions.sh, not on a running web server. Rendering the real thing
# means calling createSSLCA(), which mints a PKI, writes to /etc and restarts
# services. The same trade-off as fos's tests/checks/*-config.sh harnesses,
# which assert on the kernel config rather than on a booted kernel. So this
# catches "someone dropped a directory from the list" -- the actual regression
# risk -- and not "nginx parses the result".
#
# Three things are pinned:
#
#   1. Every netboot-reachable directory is excluded, in BOTH web servers.
#      service/ipxe/ is the obvious one. service/secureboot/ is not, and was
#      missing: IpxeBootMenu imgfetches MOK.der and chains mmx64.efi /
#      arm64-efi/mmaa64.efi out of it, so Secure Boot enrollment was being
#      redirected onto an HTTPS iPXE could not validate. service/uboot/ is
#      the third, and the least forgiving of the three: U-Boot's `wget` is
#      HTTP-only with no TLS at all, so it cannot fail a validation -- a 308
#      simply ends the boot with nothing on screen.
#   2. ca.cert.der is reachable over plain HTTP in BOTH web servers. Apache has
#      had this exemption since GH-529; nginx never did, which made fetching
#      the CA require already trusting the CA.
#   3. nginx's redirect stays a `location /`, never a server-level `return`.
#      That one was measured against real nginx: a server-level return runs in
#      the server rewrite phase, BEFORE location selection, so it fires for
#      every request and every exclusion above it becomes dead code -- silently.
#
# No openssl, no network, no root.
#
# Exit status 0 = pass, 1 = fail.

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
REPO="$(cd "$HERE/.." && pwd)"
FUNCS="$REPO/lib/common/functions.sh"

[[ -f $FUNCS ]] || { echo "ERROR: $FUNCS not found" >&2; exit 1; }

PASS=0
FAIL=0
ok()  { PASS=$((PASS + 1)); printf '  ok    %s\n' "$1"; }
bad() { FAIL=$((FAIL + 1)); printf '  FAIL  %s\n' "$1"; }

# countof <fixed-string> -- occurrences of a literal line fragment.
countof() { grep -cF -- "$1" "$FUNCS" 2>/dev/null || true; }

# want <expected-count> <fixed-string> <label>
want() {
    local got
    got=$(countof "$2")
    [[ $got == "$1" ]] && ok "$3" || bad "$3 (expected $1 occurrence(s), found $got)"
}

echo "vhost netboot exclusion:"

# 1. The excluded set, once per web server. Written as a loop over the
#    directory names so the two branches cannot drift apart -- if this
#    assertion is what broke, the fix is to add the directory to the loop, not
#    to relax the test.
want 2 'for nbdir in ipxe secureboot uboot; do' \
    "both web servers iterate the same netboot-reachable directory set"

want 1 'location ^~ ${WEB_root}service/${nbdir}/ {' \
    "nginx excludes each netboot directory with a prefix location"

want 1 'RewriteCond %{REQUEST_URI} !^${webrootre}service/${nbdir}/' \
    "apache excludes each netboot directory with a RewriteCond"

# `^~` specifically: a plain prefix location loses to a regex location, and
# service/ipxe/ has to beat `location /`. Without it the exclusion parses fine
# and does nothing.
if grep -qF 'location ^~ ${WEB_root}service/${nbdir}/ {' "$FUNCS"; then
    ok "nginx uses ^~, which is what beats location /"
else
    bad "nginx netboot location is not ^~ -- it will lose to location /"
fi

# 2. The CA download, in both. Deliberately NOT under the netbootproto guard:
#    the client this serves is one that trusts nothing yet, which has nothing
#    to do with which transport netboot uses.
want 1 'location = ${WEB_root}management/other/ca.cert.der {' \
    "nginx serves ca.cert.der over plain HTTP"

want 1 'RewriteRule /management/other/ca.cert.der$ - [L]' \
    "apache serves ca.cert.der over plain HTTP"

# 3. The redirect's own shape. Assert the 308 is immediately preceded by the
#    `location /` that scopes it; a server-level return would not be.
prev=$(grep -B1 -F 'return 308 https://\$host\$request_uri;' "$FUNCS" \
    | grep -F 'location / {' | wc -l | tr -d ' ')
if [[ $prev == "1" ]]; then
    ok "nginx redirect is scoped by location /, not a server-level return"
else
    bad "nginx 308 is not directly inside a 'location / {' block -- every exclusion above it is dead code"
fi

# 4. Both exclusion sets stay behind a netbootproto guard, so an install whose
#    netboot already runs on HTTPS is not given pointless carve-outs.
#
#    The guard is `!= https`, not `!= "${WEB_url_proto}"`. What would catch iPXE is
#    the REDIRECT, and the redirect is its own setting now -- comparing against
#    httpproto stopped meaning anything once httpproto became https for
#    everyone regardless of whether a redirect is emitted.
#
#    The third guard is nginx's :80 WinPE media location (#2914): it sits under
#    service/ipxe/, so it follows the same rule as that exemption.
want 3 'if [[ ${BOOT_url_proto} != https ]]; then' \
    "both exclusion sets, and the nginx :80 winpe location, are guarded on netboot not already being https"

# 5. The redirect itself, and HSTS with it, are gated on httpsRedirect -- not
#    on httpproto, which is now https on every install.
want 1 'if [[ ${WEB_https_redirect} != yes ]]; then' \
    "nginx serves :80 normally unless the redirect is on"

want 1 'if [[ ${WEB_https_redirect} == yes ]]; then' \
    "apache emits its rewrite only when the redirect is on"

# HSTS is the one setting an admin cannot take back: a browser that has seen it
# refuses plain HTTP to this host for six months from its own cache. It used to
# be emitted on the :443 server in BOTH arms, including on a plain-HTTP
# install. It must never be emitted unconditionally again.
want 2 '[[ ${WEB_https_redirect} == yes ]] && \' \
    "both HSTS emissions are gated on the redirect"

# Counted rather than pattern-matched against the continuation line: the guard
# above already proves there are exactly two guarded emissions, and this asserts
# there are exactly two emissions in total -- so none can be sitting unguarded.
want 2 'add_header Strict-Transport-Security max-age=15768000;' \
    "there are no HSTS emissions beyond the two guarded ones"

# 6. 443 is in the firewall list unconditionally: both web servers emit their
#    :443 vhost in both arms, so the port is listening on every install.
if grep -qF 'echo "443/tcp HTTPS (web UI, client check-in)"' "$FUNCS" && \
   ! grep -qF '[[ ${WEB_url_proto} == https ]] && echo "443/tcp' "$FUNCS"; then
    ok "443/tcp is advertised on every install, not only under https"
else
    bad "443/tcp is still gated on httpproto"
fi

# 7. The WinGet installer cache (FOGProject/fogproject#2236) is reachable over
#    plain HTTP, like ca.cert.der: winget downloads an InstallerUrl itself with
#    no credentials, and the manifest hash the agent got over its authenticated
#    channel pins each file. nginx emits it in both :80 server blocks (the
#    redirect arm and the serve-everything arm) so the alias exists either way;
#    Apache has one Alias, and the :80 rewrite skips it in BOTH arms, because
#    mod_rewrite runs before mod_alias and would otherwise redirect it (redirect
#    arm) or hand it to the API router (serve arm).
want 2 'location ^~ ${WEB_root}softwarecache/ {' \
    "nginx serves softwarecache/ with a ^~ prefix, in both :80 blocks"

want 2 'alias ${fogprogramdir}/softwarecache/;' \
    "nginx aliases softwarecache/ to the cache directory in both :80 blocks"

want 1 'Alias ${WEB_root}softwarecache/ ${fogprogramdir}/softwarecache/' \
    "apache aliases softwarecache/ to the cache directory"

want 2 'RewriteRule ^${webrootre}softwarecache/ - [L]' \
    "apache's :80 rewrite skips softwarecache/ in both arms"

# SetHandler None inside the cache <Directory> is what stops the vhost-level
# php FilesMatch from running a file under the Alias.
# The other three are the WinPE media <Directory> blocks (#2914): the :80 vhost
# and both :443 vhosts.
want 4 'echo "            SetHandler None" >> "$etcconf"' \
    "apache turns the php handler off inside the cache directory and the three winpe directories"

printf '\n%d passed, %d failed\n' "$PASS" "$FAIL"
[[ $FAIL -eq 0 ]] || exit 1
exit 0
