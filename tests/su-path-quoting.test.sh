#!/bin/bash
#
# A path with a quote passes the two checks that fall back to su (#4500).
#
# Without runuser, lib/common/functions.sh runs two checks through su: that the
# web user can read the client communication key, and _keaValidate(). Both put
# the path between single quotes in the -c string, so a quote in the path broke
# the command. The path is an argument now.
#
# This runs the real code, taken from functions.sh, with a PATH that has no
# runuser. The su there hands on its arguments as util-linux and BusyBox do:
# what follows the user goes to the shell after the -c string, as $0, $1, ...
#
# Usage: bash tests/su-path-quoting.test.sh
# Exit status 0 = pass, 1 = fail.

cd "$(dirname "$0")/.." || exit 1
FUNCS="$PWD/lib/common/functions.sh"
WORK="$(mktemp -d)" || exit 1
trap 'rm -rf "$WORK"' EXIT

fails=0
checks=0
check() {
    # $1 what is asserted, $2 the wanted value, $3 the value
    checks=$((checks + 1))
    [[ $2 == "$3" ]] && return 0
    fails=$((fails + 1))
    echo "FAIL: $1: want [$2], got [$3]" >&2
}

# The readability check: from the "if" above commReadable="" to the "fi" below
# the unset.
awk '
    /commReadable=""/ { on = 1; print prev }
    on { print }
    on && done { exit }
    /unset commReadable/ { done = 1 }
    { prev = $0 }
' "$FUNCS" >"$WORK/readable.sh"
sed -n '/^_keaValidate() {/,/^}/p' "$FUNCS" >"$WORK/kea.sh"
for part in readable kea; do
    check "$part: su is in the code that was taken" 1 "$(grep -c 'su -s /bin/sh -c' "$WORK/$part.sh")"
    bash -n "$WORK/$part.sh" || check "$part: the code that was taken parses" yes no
done

mkdir "$WORK/bin" || exit 1
cat >"$WORK/bin/su" <<'EOF'
#!/bin/bash
[[ $1 == -s && $3 == -c && -n $5 ]] || exit 99
shell=$2
command=$4
echo "$5" >>"$SU_LOG"
shift 5
exec "$shell" -c "$command" "$@"
EOF
# "-t FILE", as Kea: a file that it cannot open fails.
for daemon in kea-dhcp4 kea-dhcp6; do
    cat >"$WORK/bin/$daemon" <<'EOF'
#!/bin/sh
[ "$#" = 2 ] && [ "$1" = -t ] && [ -r "$2" ] || exit 1
echo "${0##*/} $2" >>"$KEA_LOG"
EOF
done
chmod +x "$WORK/bin/"*
export SU_LOG="$WORK/su.log" KEA_LOG="$WORK/kea.log"

readable() {
    # Print what the check of the key at $1 says: "ok" or "warned".
    local out
    out=$(
        PATH="$WORK/bin"
        error_log="$WORK/error.log"
        apacheuser=webuser
        PKI_client_encrypt_key="$1"
        . "$WORK/readable.sh"
    )
    case $out in
        '') echo ok ;;
        *'cannot read the client communication key'*"$1"*) echo warned ;;
        *) echo "$out" ;;
    esac
}
validate() {
    # Print the exit status of _keaValidate "$@".
    (
        PATH="$WORK/bin"
        error_log="$WORK/error.log"
        . "$WORK/kea.sh"
        _keaRunAs() { printf 'keauser'; }
        _keaValidate "$@"
        echo $?
    )
}

mkdir "$WORK/plain" "$WORK/Tom's own keys" || exit 1
for dir in "$WORK/plain" "$WORK/Tom's own keys"; do
    file="$dir/the file"
    [[ $dir == "$WORK/plain" ]] && file="$dir/file"
    echo x >"$file"
    name="${file#"$WORK"/}"

    : >"$SU_LOG"
    check "the key at [$name] is readable" ok "$(readable "$file")"
    check "the key at [$name]: su ran as the web user" webuser "$(cat "$SU_LOG")"

    : >"$SU_LOG"
    : >"$KEA_LOG"
    check "Kea reads [$name]" 0 "$(validate "$file")"
    check "Kea 6 reads [$name]" 0 "$(validate "$file" kea-dhcp6)"
    check "Kea at [$name]: each daemon got the whole path" \
        "kea-dhcp4 $file"$'\n'"kea-dhcp6 $file" "$(cat "$KEA_LOG")"
    check "Kea at [$name]: su ran as the owner" $'keauser\nkeauser' "$(cat "$SU_LOG")"
    check "Kea refuses a file that is not there, beside [$name]" 1 "$(validate "$file.gone")"

    chmod 000 "$file"
    if [[ -r $file ]]; then
        echo "note: root reads a file of mode 000, so that case is left out"
        continue
    fi
    check "the key at [$name] is not readable" warned "$(readable "$file")"
    check "Kea cannot read [$name]" 1 "$(validate "$file")"
done

if [[ $fails -gt 0 ]]; then
    echo "FAIL ($fails of $checks)" >&2
    exit 1
fi
echo "ok  $checks checks passed"
