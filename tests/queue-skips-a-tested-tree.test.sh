#!/bin/sh
# The merge queue does not test a tree again that the run of the pull request
# passed with. Without full proof, everything runs.
#
# Runs the real script of the `changes` job in .github/workflows/tests.yml,
# with a `gh` that answers from files.
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
command -v jq >/dev/null 2>&1 || { echo "SKIP: needs jq"; exit 0; }
WORK="$(mktemp -d)" || exit 1
trap 'rm -rf "$WORK"' EXIT
FAILS=0
N=0

# The block after `id: filter`, from `run: |` to the end of its indent.
awk '/^        id: filter$/ { want = 1 }
    want && /^        run: \|$/ { on = 1; want = 0; next }
    on && /^ {0,9}[^ ]/ { on = 0 }
    on { sub(/^          /, ""); print }' "$ROOT/.github/workflows/tests.yml" > "$WORK/filter.sh"
grep 'tested_by_pr()' "$WORK/filter.sh" >/dev/null || { echo "FAIL: no filter script"; exit 1; }

mkdir "$WORK/bin"
cat > "$WORK/bin/gh" <<'EOF'
#!/bin/sh
# gh api <url> [--jq <filter>]
case "$2" in
    */compare/*) f=compare ;;
    */commits/*) f=commit ;;
    */artifacts\?name=tested-tree-TREE-BASE\&*) f=artifacts ;;
    */artifacts*) echo '{"artifacts":[]}'; exit 0 ;;
    */jobs*) f=jobs ;;
    */actions/runs/*) f=run ;;
    *) exit 1 ;;
esac
[ -f "$FIX/$f" ] || exit 1
if [ "$3" = --jq ]; then jq -r "$4" "$FIX/$f"; else cat "$FIX/$f"; fi
EOF
chmod +x "$WORK/bin/gh"

fixtures() {
    rm -rf "$WORK/fix"
    mkdir "$WORK/fix"
    echo '{"base_commit":{"commit":{"tree":{"sha":"OLD"}}},"files":[{"filename":"packages/web/src/Items/Host.php","patch":"+x"}]}' > "$WORK/fix/compare"
    echo '{"commit":{"tree":{"sha":"TREE"}},"parents":[{"sha":"BASE"},{"sha":"PRHEAD"}]}' > "$WORK/fix/commit"
    echo '{"artifacts":[{"expired":false,"workflow_run":{"id":7,"head_sha":"PRHEAD"}}]}' > "$WORK/fix/artifacts"
    echo '{"event":"pull_request","head_sha":"PRHEAD","path":".github/workflows/tests.yml"}' > "$WORK/fix/run"
    echo '{"total_count":3,"jobs":[{"name":"fogproject / tests (PHP 7.4)","status":"completed","conclusion":"success"},{"name":"phpstan","status":"completed","conclusion":"success"},{"name":"fogproject / upgrade rehearsal","status":"completed","conclusion":"skipped"}]}' > "$WORK/fix/jobs"
}
# edit FILE FILTER: change one answer
edit() {
    jq "$2" "$WORK/fix/$1" > "$WORK/new" && mv "$WORK/new" "$WORK/fix/$1"
}
# expect WHAT EVENT PHPSTAN: run the filter and read its phpstan output
expect() {
    N=$((N + 1))
    : > "$WORK/out"
    PATH="$WORK/bin:$PATH" FIX="$WORK/fix" REPO=o/r EVENT="$2" PR_BASE=BASE PR_HEAD=PRHEAD MG_BASE=BASE MG_HEAD=QUEUE \
        GITHUB_OUTPUT="$WORK/out" GITHUB_STEP_SUMMARY=/dev/null bash "$WORK/filter.sh" > "$WORK/log" 2>&1
    got="$(sed -n 's/^phpstan=//p' "$WORK/out")"
    floor="$(sed -n 's/^db_floor=//p' "$WORK/out")"
    if [ "$got" != "$3" ] || [ "$floor" != "$3" ]; then
        echo "FAIL: $1: phpstan=$got db_floor=$floor, expected $3"
        sed 's/^/    /' "$WORK/log"
        FAILS=$((FAILS + 1))
    fi
}

fixtures
expect "the pull request passed with this tree" merge_group false
grep '^suite_tests=tests/' "$WORK/out" >/dev/null || { echo "FAIL: no test reports"; FAILS=$((FAILS + 1)); }
expect "the run of the pull request itself" pull_request true
edit commit '.commit.tree.sha = "OTHER"'; expect "something merged in between" merge_group true
fixtures; edit commit '.parents[0].sha = "OTHERBASE"'; expect "the run had another base, also with this tree" merge_group true
fixtures; edit commit '.parents[1].sha = "NEWER"'; expect "the record is of another head" merge_group true
fixtures; edit commit '.parents = [.parents[0]]'; expect "the queue commit is no merge" merge_group true
fixtures; edit artifacts '.artifacts[0].expired = true'; expect "the record expired" merge_group true
fixtures; edit run '.event = "push"'; expect "the record is of another event" merge_group true
fixtures; edit run '.path = ".github/workflows/other.yml"'; expect "the record is of another workflow" merge_group true
fixtures; edit jobs '.jobs[0].conclusion = "failure"'; expect "the suite failed" merge_group true
fixtures; edit jobs '.jobs[0].conclusion = "skipped"'; expect "the suite did not run" merge_group true
fixtures; edit jobs '.jobs[1].conclusion = "skipped"'; expect "phpstan did not run" merge_group true
fixtures; edit jobs '.jobs[2] += {"status":"in_progress","conclusion":null}'; expect "a job still runs" merge_group true
fixtures; edit jobs '.jobs[2].conclusion = "timed_out"'; expect "a job timed out" merge_group true
fixtures; edit jobs '.total_count = 101'; expect "the list of jobs is not complete" merge_group true
for f in commit artifacts run jobs; do
    fixtures; rm "$WORK/fix/$f"; expect "no answer about: $f" merge_group true
done
fixtures; edit compare '.files[0].filename = ".github/workflows/tests.yml"'; expect "a change of the pipeline itself" merge_group true

[ "$FAILS" -eq 0 ] || { echo "$FAILS of $N checks failed"; exit 1; }
echo "ok  $N checks passed"
