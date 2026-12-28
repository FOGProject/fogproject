#!/bin/bash
#
# GH-2704: a rate-limited GitHub API answer must not end the install.
#
# downloadfiles() reads the FOS tag and versions from a GitHub API call,
# unauthenticated unless GITHUB_TOKEN is set. A rate-limited address gets a 403 body: the tag reads
# "null" and the versions are empty. The copy step then ran
# `attr -s version -V $kern_version <file>` with the empty value unquoted,
# attr printed its usage and failed, and errorStat ended the install at
# "Copying binaries" although every file had downloaded.
#
# This runs the real _stampFosAttr() with attr and errorStat stubbed: an
# empty or "null" value is logged and skipped, a real value is stamped, and
# a real attr failure still reaches errorStat. It also checks that every
# stamp in downloadfiles() goes through the helper.
#
# Usage: bash tests/installer-fos-attr-stamp.test.sh
# Exit status 0 = pass, 1 = fail.

cd "$(dirname "$0")/.." || exit 1
FUNCS="${FUNCS:-lib/common/functions.sh}"
[[ -r $FUNCS ]] || { echo "cannot read $FUNCS"; exit 1; }

PASS=0
FAIL=0
ok() { echo "  ok   $1"; PASS=$((PASS + 1)); }
bad() { echo "  FAIL $1"; FAIL=$((FAIL + 1)); }
body() {
    awk -v fn="$1" '
        $0 ~ "^" fn "\\(\\) \\{" { inside = 1 }
        inside { print }
        inside && /^}/ { exit }
    ' "$2"
}

helper="$(body _stampFosAttr "$FUNCS")"
dl="$(body downloadfiles "$FUNCS" | grep -vE '^[[:space:]]*#')"
[[ -n $dl ]] || { echo "downloadfiles() not found in $FUNCS"; exit 1; }

echo "1. every FOS stamp in downloadfiles() goes through _stampFosAttr"
if printf '%s\n' "$dl" | grep -qE '^[[:space:]]*attr -s'; then
    bad "downloadfiles() still calls attr -s directly"
else
    ok "no direct attr -s in downloadfiles()"
fi
n="$(printf '%s\n' "$dl" | grep -cE '_stampFosAttr (version|tag_name) "\$(kern_version|build_version|tag_name)"')"
[[ $n -eq 12 ]] && ok "12 stamps, each value quoted" || bad "expected 12 quoted stamps, found $n"

echo "2. the helper skips an unknown value and stamps a known one"
if [[ -z $helper ]]; then
    bad "_stampFosAttr() not found in $FUNCS"
else
    tmp="$(mktemp -d)" || exit 1
    trap 'rm -rf "$tmp"' EXIT
    run() {
        # $1 = value, $2 = what the attr stub exits with
        (
            error_log="$tmp/err.log"
            : >"$error_log"
            attr() { printf '%s\n' "$*" >>"$tmp/attr.calls"; return "$ATTR_RC"; }
            errorStat() { echo "ERRORSTAT $1"; }
            ATTR_RC="$2"
            : >"$tmp/attr.calls"
            eval "$helper"
            _stampFosAttr version "$1" /srv/ipxe/bzImage
            echo "CALLS $(wc -l <"$tmp/attr.calls")"
            echo "LOG $(cat "$error_log")"
        )
    }
    out="$(run '' 0)"
    [[ $out == *"CALLS 0"* && $out != *ERRORSTAT* ]] && ok "an empty value is skipped, no errorStat" \
        || bad "empty value: $out"
    [[ $out == *"left without it"* ]] && ok "the skip is logged" || bad "the skip is not logged: $out"
    out="$(run null 0)"
    [[ $out == *"CALLS 0"* && $out != *ERRORSTAT* ]] && ok "a \"null\" tag is skipped, no errorStat" \
        || bad "null value: $out"
    out="$(run 6.12.4 0)"
    [[ $out == *"CALLS 1"* && $out != *ERRORSTAT* ]] && ok "a real value is stamped" || bad "real value: $out"
    # The calls file is left as the last run wrote it.
    grep -qx -- '-s version -V 6.12.4 /srv/ipxe/bzImage' "$tmp/attr.calls" \
        && ok "attr gets the name, the value and the file" \
        || bad "attr arguments: $(cat "$tmp/attr.calls")"
    out="$(run 6.12.4 1)"
    [[ $out == *"ERRORSTAT 1"* ]] && ok "a real attr failure still reaches errorStat" \
        || bad "attr failure: $out"
fi

echo "3. a non-200 API answer is named in the log"
# From the declaration to the jq parse; the `local` line itself is dropped,
# since this runs outside a function.
fetch="$(printf '%s\n' "$dl" | awk '/local fosApi fosApiCode/ { on = 1; next } on { print } on && /^[[:space:]]*fileversions=/ { exit }')"
if [[ -z $fetch ]]; then
    bad "downloadfiles() keeps no status for the API call"
else
    tmp2="$(mktemp -d)" || exit 1
    api() {
        # $1 = body, $2 = status the curl stub reports
        (
            error_log="$tmp2/err.log"
            : >"$error_log"
            inetConnectTimeout=1 inetMaxTime=1 fosRelease=releases/latest
            # Like real curl: the status line is there only when -w asks for it.
            # The arguments and the -K config on stdin are kept for section 4.
            curl() {
                printf '%s\n' "$*" >"$tmp2/argv"
                cat >"$tmp2/stdin"
                if [[ $* == *'%{http_code}'* ]]; then printf '%s\n%s' "$STUB_BODY" "$STUB_CODE"
                else printf '%s' "$STUB_BODY"; fi
            }
            STUB_BODY="$1" STUB_CODE="$2"
            eval "$fetch"
            echo "TAG $(printf '%s' "$fileversions" | awk -F'|' '{print $1}')"
            echo "LOG $(cat "$error_log")"
        )
    }
    out="$(api '{"message":"API rate limit exceeded"}' 403)"
    [[ $out == *"answered HTTP 403"* ]] && ok "a 403 is logged by status" || bad "403: $out"
    [[ $out == *"TAG null"* ]] && ok "the tag reads null, which _stampFosAttr skips" || bad "403 tag: $out"
    out="$(api '{"tag_name":"v1.7.0","body":"Linux kernel 6.18.65"}' 200)"
    [[ $out == *'TAG "v1.7.0"'* && $out != *"answered HTTP"* ]] && ok "a 200 is parsed as before and not logged" \
        || bad "200: $out"

    echo "4. a GITHUB_TOKEN is sent on stdin, never in the arguments"
    tok='not-a-real-token-2704'
    GITHUB_TOKEN="$tok" api '{"tag_name":"v1.7.0"}' 200 >/dev/null
    grep -qx "header = \"Authorization: Bearer $tok\"" "$tmp2/stdin" \
        && ok "the token reaches curl as a -K config line" || bad "stdin: $(cat "$tmp2/stdin")"
    grep -q -- "$tok" "$tmp2/argv" && bad "the token is in curl's arguments" \
        || ok "the token is not in curl's arguments"
    grep -q -- '-K -' "$tmp2/argv" && ok "curl reads its config from stdin" || bad "argv: $(cat "$tmp2/argv")"
    GITHUB_TOKEN='' api '{"tag_name":"v1.7.0"}' 200 >/dev/null
    grep -q Authorization "$tmp2/stdin" && bad "an empty GITHUB_TOKEN still sends a header" \
        || ok "no token, no Authorization header"
    rm -rf "$tmp2"
fi

echo
echo "$PASS passed, $FAIL failed"
[[ $FAIL -eq 0 ]]
