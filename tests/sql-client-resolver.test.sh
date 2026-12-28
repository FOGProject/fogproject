#!/bin/bash
#
# Guards #2526: the installer picks the database client programs once.
#
#   tests/sql-client-resolver.test.sh
#
# MariaDB's old program names (mysql, mysqldump, mysqladmin) are deprecated
# aliases: Alpine 3.22 prints a warning on every call, and a release that drops
# them breaks a host that ships only the new names. _resolveSqlClients() must
# prefer mariadb, mariadb-dump and mariadb-admin when they are on the PATH, and
# fall back to the old names when they are not. installfog.sh must resolve
# again after installPackages, because a fresh install has no client until then.
#
# The function is extracted from functions.sh and run with a private PATH that
# holds only stub programs, so the host's own client never matters.
#
# Exit status 0 = pass, 1 = fail.

cd "$(dirname "$0")/.." || exit 1
FUNCS="lib/common/functions.sh"
INSTALLER="bin/installfog.sh"
[[ -r $FUNCS && -r $INSTALLER ]] || { echo "run this from the repository"; exit 1; }

PASS=0
FAIL=0
ok()  { PASS=$((PASS + 1)); printf '  ok    %s\n' "$1"; }
bad() { FAIL=$((FAIL + 1)); printf '  FAIL  %s\n' "$1"; }

tmp=$(mktemp -d) || exit 1
trap 'rm -rf "$tmp"' EXIT

# The function body alone, comments stripped.
awk '
    /^_resolveSqlClients\(\) \{/ { inside = 1 }
    inside { print }
    inside && /^}/ { exit }
' "$FUNCS" | grep -vE '^[[:space:]]*#' > "$tmp/resolver.sh"

if ! grep -q '_resolveSqlClients' "$tmp/resolver.sh"; then
    bad "_resolveSqlClients is not defined in $FUNCS"
    echo; echo "$PASS passed, $FAIL failed"; exit 1
fi

# resolve <label> <expected "client dump admin"> <stub names...>
resolve() {
    local label=$1 expect=$2 d got n
    shift 2
    d=$(mktemp -d "$tmp/bin.XXXXXX") || exit 1
    for n in "$@"; do
        printf '#!/bin/sh\nexit 0\n' > "$d/$n"
        chmod +x "$d/$n"
    done
    # A private PATH: only the stubs. The function uses only builtins.
    got=$(env -i PATH="$d" "$BASH" -c '. "$1"; _resolveSqlClients; echo "$sqlclient $sqldump $sqladmin"' _ "$tmp/resolver.sh")
    if [[ $got == "$expect" ]]; then
        ok "$label"
    else
        bad "$label -- got '$got', want '$expect'"
    fi
}

echo "1. _resolveSqlClients"
resolve "all three mariadb names on the PATH are used" \
    "mariadb mariadb-dump mariadb-admin" mariadb mariadb-dump mariadb-admin mysql mysqldump mysqladmin
resolve "mariadb names alone are used" \
    "mariadb mariadb-dump mariadb-admin" mariadb mariadb-dump mariadb-admin
resolve "only the mysql names: they are used" \
    "mysql mysqldump mysqladmin" mysql mysqldump mysqladmin
resolve "nothing on the PATH: the mysql names are the default" \
    "mysql mysqldump mysqladmin"
resolve "each tool is picked on its own" \
    "mariadb mysqldump mariadb-admin" mariadb mysql mysqldump mariadb-admin

echo
echo "2. installfog.sh resolves again after installPackages"
# The first real call of installPackages (not a comment), then the resolver
# call must follow it before the next ten lines are out.
ip=$(grep -nE '^[[:space:]]+installPackages[[:space:]]*$' "$INSTALLER" | head -1 | cut -d: -f1)
rs=$(grep -nE '^[[:space:]]+_resolveSqlClients[[:space:]]*$' "$INSTALLER" | head -1 | cut -d: -f1)
if [[ -z $ip ]]; then
    bad "installfog.sh no longer calls installPackages"
elif [[ -z $rs ]]; then
    bad "installfog.sh never calls _resolveSqlClients"
elif (( rs > ip && rs - ip <= 5 )); then
    ok "_resolveSqlClients (line $rs) follows installPackages (line $ip)"
else
    bad "_resolveSqlClients (line $rs) is not right after installPackages (line $ip)"
fi

echo
echo "$PASS passed, $FAIL failed"
[[ $FAIL -eq 0 ]]
