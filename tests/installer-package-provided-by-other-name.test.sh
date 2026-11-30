#!/bin/bash
#
# The installer must accept a package name that another installed package
# provides.
#
#   tests/installer-package-provided-by-other-name.test.sh
#
# GH-2249. On Oracle Linux 10 with Remi's PHP 8.6, the zip extension ships as
# php-zip, and php-zip carries "Provides: php-pecl-zip". FOG asks for
# php-pecl-zip. `dnf install php-pecl-zip` succeeds and installs php-zip. Then
# confirmPackageInstallation checked the NAME php-pecl-zip against
# `rpm -qa --qf '%{NAME}'`, found nothing, and ended the install:
#
#   Checking package: php-pecl-zip ................. Failed!
#
# This test lifts pkgProvider() from lib/redhat/config.sh, and pkgIsInstalled()
# and confirmPackageInstallation() from lib/common/functions.sh. It EXECUTES
# them against a stand-in rpm(8). The stand-in answers the way that box did.
# Take the pkgProvider fallback out of confirmPackageInstallation and the
# "a name provided by another package passes" assertion goes red.
#
# The same box logged "Package php-pecl-zip available, but not installed" at
# "Updating packages as needed", because `dnf update` does not resolve
# provides. dnf 5 fails the whole update on that name. pkgUpdateNames() gives
# the updater the provider's name instead. It is lifted and executed too.
#
# No root, no network, no rpm, no FOG install.
#
# Usage: bash tests/installer-package-provided-by-other-name.test.sh
# Exit status 0 = pass, 1 = fail.

root=$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")/.." && pwd)
functions="$root/lib/common/functions.sh"
redhat="$root/lib/redhat/config.sh"

pass=0
fail=0

check() {
    if [[ $2 -eq 0 ]]; then
        pass=$((pass + 1))
    else
        fail=$((fail + 1))
        printf '  FAIL  %s\n' "$1"
    fi
}

# Lifted rather than sourced, same as tests/installer-epel-already-provided.test.sh:
# both files assume a full installer environment.
lift() {
    awk -v fn="$1" '
        $0 ~ "^" fn "\\(\\) \\{" { grab = 1 }
        grab { print }
        grab && /^\}/ { exit }
    ' "$2"
}

for spec in "pkgProvider:$redhat" "pkgIsInstalled:$functions" "confirmPackageInstallation:$functions" "pkgUpdateNames:$functions"; do
    fn=${spec%%:*}
    file=${spec#*:}
    snippet=$(lift "$fn" "$file")
    if ! grep -q "^$fn() {" <<< "$snippet"; then
        echo "FAIL: could not find $fn() in ${file#$root/}." >&2
        echo "  If it moved or was renamed, point this test at it -- do not" >&2
        echo "  delete the assertions." >&2
        exit 1
    fi
    eval "$snippet"
done

# Stand-in rpm(8). php-zip is installed and provides php-pecl-zip. Nothing
# provides php-missing. Output matches rpm 4.19: the "no package provides"
# line goes to stdout, with status 1.
rpm() {
    local last=${!#}
    case $last in
        php-zip|php-pecl-zip) echo "php-zip"; return 0 ;;
        # httpd is installed by name. A provider listed first must not
        # replace it (the curl / curl-minimal case).
        httpd) echo "httpd-alt"; return 0 ;;
        *) echo "no package provides $last"; return 1 ;;
    esac
}

# The installed set as `rpm -qa --qf '%{NAME}\n'` reports it on that box.
declare -A pkgInstalledSet=()
loadInstalledSet() { pkgInstalledSet=([php-zip]=1 [httpd]=1); }
dots() { :; }
failures=()
errorStat() { [[ $1 -eq 0 ]] || failures+=("$x"); }

# --- pkgProvider -------------------------------------------------------------
got=$(pkgProvider php-pecl-zip)
check "pkgProvider names php-zip for php-pecl-zip (got '$got')" $([[ $got == php-zip ]]; echo $?)
got=$(pkgProvider php-missing)
rc=$?
check "pkgProvider fails for a name nothing provides (rc=$rc)" $([[ $rc -ne 0 ]]; echo $?)
check "pkgProvider prints nothing for a name nothing provides (got '$got')" $([[ -z $got ]]; echo $?)

# --- confirmPackageInstallation ---------------------------------------------
FOG_packages="httpd php-pecl-zip"
failures=()
confirmPackageInstallation
check "a name provided by another package passes (failed: ${failures[*]})" $([[ ${#failures[@]} -eq 0 ]]; echo $?)

FOG_packages="httpd php-missing"
failures=()
confirmPackageInstallation
check "a name nothing provides still fails (failed: ${failures[*]})" $([[ ${failures[*]} == php-missing ]]; echo $?)

# --- pkgUpdateNames ----------------------------------------------------------
# `dnf update php-pecl-zip` does not resolve provides. With only php-zip
# installed it printed "No match for argument" and the step failed.
loadInstalledSet
got=$(pkgUpdateNames httpd php-pecl-zip php-missing)
check "the updater gets php-zip for php-pecl-zip (got '$got')" $([[ $got == 'httpd php-zip php-missing' ]]; echo $?)

# The updater call reads the installed set fresh, and passes the mapped names.
# Text, not behavior: installPackages cannot run here.
loop=$(lift installPackages "$functions")
# loadInstalledSet must sit between the step's dots line and the updater call.
awk '
    /Updating packages as needed/ { step = 1 }
    step && /^[[:space:]]*loadInstalledSet[[:space:]]*$/ { reread = 1 }
    step && /\$packageupdater/ { found = 1; exit }
    END { exit !(found && reread) }
' <<< "$loop"
check "installPackages re-reads the installed set before the update" $?
grep -q '\$packageupdater \$(pkgUpdateNames \${FOG_packages})' <<< "$loop"
check "installPackages passes the mapped names to the updater" $?

# --- the common default knows no provides -----------------------------------
grep -q '^pkgProvider() { return 1; }$' "$functions"
check "lib/common/functions.sh defaults pkgProvider to 'none'" $?

echo "installer-package-provided-by-other-name: $pass passed, $fail failed"
[[ $fail -eq 0 ]]
