#!/bin/bash
#
# Pins that FOG's scripts reach a server with Unix line endings (#3905).
#
#   tests/installer-crlf-scripts.test.sh
#
# A checkout made on Windows (core.autocrlf=true) held Windows line endings in
# every script without a .sh or .php extension. The installer copied them and
# printed "Done", and Linux could not start one of them.
#
#   A. A clone with core.autocrlf=true has Unix line endings in every tracked
#      script with a #! line, and the binary files are unchanged.
#   B. The installer's real functions, run on a source tree with Windows line
#      endings: the installed copies start, a binary file is copied unchanged,
#      and the source tree is not changed.
#   C. "Done" is printed only for a helper that can start, and the check runs
#      nothing in the helper.
#
# No root: a stub install(1) drops the owner options. No network.
#
# Exit status 0 = pass, 1 = fail.

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
REPO="$(cd "$HERE/.." && pwd)"
FUNCS="$REPO/lib/common/functions.sh"
[[ -f $FUNCS ]] || { echo "ERROR: $FUNCS not found" >&2; exit 1; }

PASS=0 FAIL=0
ok()  { PASS=$((PASS + 1)); printf '  ok    %s\n' "$1"; }
bad() { FAIL=$((FAIL + 1)); printf '  FAIL  %s\n' "$1"; }
has_cr() { LC_ALL=C grep -q $'\r' "$1"; }
crlf() { LC_ALL=C sed -i 's/$/\r/' "$1"; }

WORK="$(mktemp -d)" || exit 1
trap 'rm -rf "$WORK"' EXIT

echo "A. a clone with core.autocrlf=true"
# The tracked files as they are now, .gitattributes included, committed to a
# new repository. The repository's own history can be shallow or absent.
if [[ ! -e $REPO/.git ]]; then
    echo "  SKIP  not a git checkout"
else
    git init -q "$WORK/repo"
    # safe.directory: CI can run this as another user than the checkout's.
    git -c safe.directory='*' -C "$REPO" ls-files -z \
        | (cd "$REPO" && while IFS= read -r -d '' f; do [[ -f $f ]] && printf '%s\0' "$f"; done) \
        | tar -C "$REPO" --null -T - -cf - | tar -C "$WORK/repo" -xf -
    git -C "$WORK/repo" -c core.autocrlf=false add -A -f . >/dev/null 2>&1
    git -C "$WORK/repo" -c user.name=test -c user.email=test@example.invalid \
        -c commit.gpgsign=false -c core.hooksPath=/dev/null commit -qm test
    git clone -q -c core.autocrlf=true "$WORK/repo" "$WORK/win"
    scripts=0 crs='' changed=''
    while IFS= read -r -d '' f; do
        [[ -f $WORK/win/$f ]] || continue
        if [[ $(head -c 2 "$WORK/win/$f" | tr -d '\0') == '#!' ]]; then
            scripts=$((scripts + 1))
            has_cr "$WORK/win/$f" && crs+=" $f"
        fi
        cmp -s "$REPO/$f" "$WORK/win/$f" || changed+=" $f"
    done < <(git -C "$WORK/repo" ls-files -z)
    [[ $scripts -gt 100 ]] && ok "found $scripts tracked scripts" || bad "found only $scripts tracked scripts"
    [[ -z $crs ]] && ok "no script has a carriage return" || bad "carriage returns in:$crs"
    [[ -z $changed ]] && ok "every file, binaries included, has the bytes of the source" || bad "changed in the clone:$changed"
fi

# shellcheck source=/dev/null
. "$FUNCS" >/dev/null 2>&1
dots() { :; }
errorStat() { :; }
setSELinuxContext() { :; }
retireInitScript() { :; }
enableInitScript() { :; }
chown() { :; }
visudo() { return 0; }
install() {
    local args=()
    while [[ $# -gt 0 ]]; do
        case $1 in
            -o|-g) shift 2 ;;
            *) args+=("$1"); shift ;;
        esac
    done
    command install "${args[@]}"
}
error_log="$WORK/error.log"
apacheuser="$(id -un)"
systemctl=no
FOG_os_id=2
FOG_install_type=N

echo "B. the installer, on a source tree with Windows line endings"
src="$WORK/src"
mkdir -p "$src/bin" "$src/packages"
cp -R "$REPO/packages/pki" "$REPO/packages/secureboot" "$REPO/packages/init.d" \
    "$REPO/packages/systemd" "$REPO/packages/service" "$REPO/packages/selinux" "$src/packages/"
while IFS= read -r -d '' f; do crlf "$f"; done \
    < <(find "$src/packages" -type f ! -name '*.crt' -print0)
# A binary file with CR LF inside, in a folder that the installer copies.
printf 'MZ\000\001\r\nbody\r\n' > "$src/packages/service/lib/blob.bin"
sum() { (cd "$src" && find . -type f -exec cksum {} + | sort); }
before="$(sum)"
cd "$src/bin" || exit 1

out="$WORK/helper"
_installScript 0755 ../packages/pki/renewal-helper "$out"
[[ -x $out ]] && ! has_cr "$out" && ok "_installScript: Unix line endings, executable" \
    || bad "_installScript left carriage returns or no x bit"
"$out" --help >/dev/null 2>&1 && ok "the installed renewal-helper runs" || bad "the installed renewal-helper does not run"
_installScript 0755 ../packages/service/lib/blob.bin "$out.bin"
cmp -s ../packages/service/lib/blob.bin "$out.bin" && ok "a binary file is installed unchanged" \
    || bad "a binary file was changed"
crt=../packages/secureboot/mscerts/MicCorUEFCA2011.crt
_installScript 0644 "$crt" "$out.crt"
cmp -s "$crt" "$out.crt" && ok "a DER certificate is installed unchanged" || bad "a DER certificate was changed"
_installScript 0755 ../packages/pki/no-such-file "$out.none" && bad "a missing source reports success" \
    || ok "a missing source reports failure"

for d in init.d/ubuntu init.d/redhat init.d/alpine systemd; do
    initdsrc="../packages/$d"
    initdpath="$WORK/init/$d"
    servicedst=/opt/fog/service
    mkdir -p "$initdpath"
    installInitScript >/dev/null 2>&1
    left=$(LC_ALL=C grep -rl $'\r' "$initdpath")
    n=$(find "$initdpath" -type f | wc -l)
    [[ -z $left && $n -gt 5 ]] && ok "installInitScript: $d, $n files" || bad "installInitScript: $d, $n files, left: $left"
done

servicesrc=../packages/service
fogprogramdir="$WORK/opt/fog"
servicedst="$fogprogramdir/service"
servicelogs="$WORK/log/fog"
installFOGServices >/dev/null 2>&1
left=$(LC_ALL=C grep -rl $'\r' "$servicedst" | grep -v 'blob.bin$')
[[ -f $servicedst/lib/service_lib.php && -z $left ]] && ok "installFOGServices: the daemons" \
    || bad "installFOGServices left carriage returns in: $left"
cmp -s ../packages/service/lib/blob.bin "$servicedst/lib/blob.bin" && ok "installFOGServices: a binary file is unchanged" \
    || bad "installFOGServices changed a binary file"
real_unix=$(declare -f _unixLineEndings)
_unixLineEndings() { return 1; }
said=$(installFOGServices 2>&1)
eval "$real_unix"
[[ $said == *"line endings could not be set"* ]] && ok "installFOGServices: a failed conversion is reported" \
    || bad "installFOGServices hid a failed conversion: $said"

# checkmodule refuses a carriage return, so the policy source needs it too.
# The stub keeps what the compiler was given; the module is not built.
(
    selinuxenabled() { return 0; }
    semodule() { return 0; }
    semodule_package() { return 0; }
    checkmodule() { cp fog.te "$WORK/compiled.te"; }
    installSELinuxModule
) >/dev/null 2>&1
[[ -s $WORK/compiled.te ]] && ! has_cr "$WORK/compiled.te" && ok "installSELinuxModule: the policy source" \
    || bad "installSELinuxModule compiled carriage returns, or nothing"

echo "C. \"Done\" only for a helper that can start"
# The three helpers that sudo runs, through their real installer functions.
# sudoersfile is /etc/sudoers.d/..., which this test must not write.
eval "$(declare -f _installNodeCertSigner _installPkiAdminHelper _installSecureBootSigner \
    | sed "s|/etc/sudoers.d/|$WORK/sudoers.d/|")"
mkdir -p "$WORK/sudoers.d" "$WORK/zone/ca"
_pkiZoneDir() { echo "$WORK/zone"; }
_customPkiDir() { echo "$WORK/zone"; }
_secureBootCertPem() { echo "$WORK/zone/pem"; }
: > "$WORK/zone/ca/web.pem"
PKI_web_ca_cert="$WORK/zone/ca/web.pem"
PKI_root_ca_cert="$WORK/zone/ca/root.pem"
PKI_sb_codesign_key="$WORK/zone/key"
PKI_sb_codesign_cert="$WORK/zone/pem"
for pair in _installNodeCertSigner:fog-sign-node-cert \
    _installPkiAdminHelper:fog-pki-admin \
    _installSecureBootSigner:fog-sign-kernel; do
    fn=${pair%%:*} name=${pair#*:}
    said=$("$fn" 2>&1)
    [[ $said == *Done* && $said != *Failed* ]] && ok "$fn: Done" || bad "$fn printed: $said"
    has_cr "$fogprogramdir/bin/$name" && bad "$name has carriage returns" || ok "$name has Unix line endings"
    # The same helper, left with Windows line endings.
    _unixLineEndings() { :; }
    said=$("$fn" 2>&1)
    [[ $said == *Failed*"$name is installed but cannot start"* && $said != *Done* ]] \
        && ok "$fn: a helper that cannot start is Failed" || bad "$fn printed: $said"
    eval "$real_unix"
done

printf '#!/bin/bash\n: > "%s/ran"\n' "$WORK" > "$out"
chmod 755 "$out"
[[ $(_reportHelperStart "$out" x) == Done && ! -e $WORK/ran ]] && ok "the check starts the helper and runs nothing in it" \
    || bad "the check ran the helper's code"

[[ $(sum) == "$before" ]] && ok "the source tree is not changed" || bad "the source tree was changed"

echo
echo "$PASS passed, $FAIL failed"
(( FAIL == 0 ))
