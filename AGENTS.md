# AGENTS.md — how a coding agent works in this repo

This file is for any coding agent: Claude Code, the GitHub Copilot coding agent,
the Claude agent in Copilot, Copilot CLI, Codex, and others. It holds the work
method. `CLAUDE.md` holds the project facts: the architecture, the branch model,
the test rules, and the conventions. **Read `CLAUDE.md` first.** An agent that
loads `CLAUDE.md` on its own still follows this file.

When this file and `CLAUDE.md` disagree, `CLAUDE.md` wins. Report the conflict
in the pull request body.

## Before you write code

- **Pick the base branch from the table in `CLAUDE.md`, "Feature development
  order".** First check if a release candidate is open: that decides where a fix
  goes. With no candidate, a fix goes to `dev-branch`. With one, it goes to the
  `working-*` branch of the candidate, and only a severe fix goes to
  `dev-branch`. A feature goes to the `working-*` branch of a later release.
  Never open a second pull request of the same fix into another branch.
- **Read the issue and its comments.** The maintainer often decides the design
  in a comment. Do not reopen a decision that a comment already made.
- **Plan first when the change is risky.** Risky means: authentication, a
  permission or trust check, a credential, a schema step, a REST route, or
  data loss. Write the plan in the pull request body before the code. Name the
  real alternatives and why you did not pick them.

## Write the change

- **Write the minimum code that solves the problem.** Add no speculative
  feature, no single-use abstraction, and no option the issue did not ask for.
  Match the style of the file you edit.
- **Find the class of the bug.** Before you call a fix done, ask what other
  input causes the same failure. Fix the same failure in the same pull
  request. Name the related failures you leave, and say why.
- **Never remove existing behavior silently.** A bug fix may change behavior.
  Name each behavior change in the first lines of the pull request body.
- **A change to what a writer emits has readers.** When you change an export, a
  file format or an API body, find the code that reads it back. Test the round
  trip.
- **A feature that spans two components states the old-version case.** FOS,
  the FOG client and iPXE release on their own. Write one plain sentence for
  the old component, for example "an older FOS ignores the setting and deploys
  to the usual disk". Put it in the pull request body and the docs.
- **US English** in code, comments, docs, commits and pull request bodies.
  `tests/us-spelling.test.php` enforces it.

## Test the change

- **A test is not a gate until it fails on the old code.** Put the defect back,
  run the test, and watch it fail. Then restore the fix.
- **Test a fix about order or timing through its real caller.** A test that
  sets the state by hand proves the branch, not the fix.
- **Follow the parallel-test rules in `CLAUDE.md`, "Tests run in parallel".**
  CI runs every test at the same time, in no fixed order.
- **Run `sh tests/prepush.sh` before every push.** It runs the source-lint
  tests, every database-free test the branch adds or changes, and `php -l` on
  every changed PHP file. It needs PHP and no database. A failure blocks the
  push.
- **Do not run `sh tests/schema-local.sh` as a step before a pull request.**
  CI runs the mariadb:11.8 and mysql:8.0.13 schema legs on a pull request that
  changes the schema. The script is an optional tool to reproduce a red leg.
- **Do not run the full suite locally.** CI runs `tests/run-all.sh` on every
  pull request and again in the merge queue. Run the tests your change touches.
  Search `tests/` for the files and symbols you changed: a test elsewhere can
  pin your code.
- **Run both `phpstan` passes when you change PHP.** The commands are in
  `CLAUDE.md`, "The `phpstan` check is two passes".

## Open the pull request

- **The body starts with what changed and why.** Then list each behavior
  change. Then give the tests you ran and their result.
- **Add the `Docs:` line.** The three forms are in `CLAUDE.md`,
  "Documentation".
- **Link the issue** with `Fixes #<n>`, or `Refs #<n>` for one phase of a
  larger issue.
- **A UI change gets screenshots** of each new or changed screen, in light and
  dark themes. If you cannot run the web UI, say so in the body.
- **Put no model name in a pull request title, a pull request body, or a code
  comment.** A commit trailer may name the model. See `CLAUDE.md`, "Commit
  authorship".
- **Do not set or override the git author.** Commit as the identity that the
  environment already gives you.

## After the pull request opens

- **Watch the checks until they finish.** Fix a red check in the same pull
  request. When the base branch causes the failure, prove it: show that the
  same job fails the same way on the base.
- **Fix each review finding about behavior.** Fix a wording finding in the same
  round, or drop it with a reason.
- **Do not merge.** A maintainer merges. After a fix merges, the
  maintainer opens the merge-up pull request into the later branch.

## Security

- **Never read, print or commit a credential.** On a FOG server,
  `/opt/fog/.fogsettings` and `packages/web/commons/config.class.php` hold the
  database password. A test uses its own throwaway values.
- **Report a security bug privately.** Follow `SECURITY.md`. Do not describe an
  unfixed vulnerability in a public issue or pull request.
- **An authentication or permission change needs the maintainer's approval
  first.** Stop and ask in the issue before you build it.
