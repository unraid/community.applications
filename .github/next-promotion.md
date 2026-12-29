# Automatic next → beta promotion PR

`next-promotion-pr.yml` runs maintenance only after a PR merges into `next`
(or a manual dispatch). Opening/updating a PR runs validation, not publication.
`tests.yml` runs the `lint`, `test` and `memory` jobs on every PR, whatever branch it
targets. On PRs into `beta` and `master`, `lint` skips only its rule against `.plg`
changes, because promotions and releases change the installers.
Repository rules decide which checks a branch requires.
GitHub reads the workflows from the PR's merge commit, so a PR gets these jobs
only once its base or head branch includes them.
A source PR merge opens or refreshes a generated package PR against `next`.
The package PR merge then refreshes the draft `next` → `beta` promotion PR.
A `push` to `next` starts the workflow, which checks GitHub's associated PRs for
that exact pushed SHA. Maintenance requires a merged PR targeting this repository's
`next` whose `merge_commit_sha` equals the pushed SHA. A separate eligibility
job checks this before entering publication concurrency, and puts the open package PR
on hold. Direct pushes skip publication. Waiting runs queue (`queue: max`) instead of replacing
each other. Maintenance also checks the current `next` head. If
another merge arrived while a run was queued, it reconciles the original
event and the newer merge. The newest source merge supplies the package marker,
and any package merge refreshes the promotion PR. The recorded merge marker
makes retries of already packaged source merges a no-op.
This supports merge, squash, and rebase PR merges, including fork PRs, using the
trusted push token. Unlike `pull_request_target`, the push trigger reads the
workflow from `next` and does not require it on the default branch. The job
always checks out trusted `next`, never a PR head. After the package PR
merges, it creates a draft `next` → `beta` PR when there is a file difference,
or updates the existing PR. Duplicate events are serialized and an unchanged
body is not written again. Existing PR titles are preserved. Every promotion
refresh returns a ready promotion PR to draft, including when its description
is already current. This deliberately
revokes a manual ready-for-review toggle on the next maintenance event. A
maintainer must explicitly mark the reviewed promotion ready before merging.

The generated overview lists merged-into-next PRs whose merge commits are in
`next` but not `beta`, ordered by merge time, with links and short excerpts from
their descriptions. Squash and rebase merges use GitHub's associated-PR API.
The pinned branch comparison also exposes direct commits. This describes Git
history, not semantic equivalence: a parallel or cherry-picked fix may already
exist in beta.

Only the section between `ca-next-promotion:start` and
`ca-next-promotion:end` is replaced. On first adoption, it is appended to the
existing description. Human integration notes and historical summaries remain
outside it. The body is fetched after the other API reads to reduce the chance
of overwriting a concurrent edit. GitHub does not offer an atomic body
compare-and-swap, so an edit in the brief final read/update interval can still
race; avoid editing the description while maintenance is running. Do not duplicate or remove just one marker; malformed markers fail
safely instead of overwriting notes. PR text is formatted as text and never
executed or evaluated as instructions.

After a source PR merges, the action regenerates the plugin payload's `ca.md5`
and commits it locally only if it changed. Entries are sorted and use GNU
`md5sum -c` format. The manifest excludes itself, symlinks, macOS metadata,
local `.claude` files, and `sftp-config.json`, matching the package exclusions.
Added and removed payload files are reflected in each run.

The action then builds the archive from the **contents** of
`source/community.applications`. Paths start at `./usr/...`, with root:root
ownership (UID/GID 0) and 0755 permissions, using the existing deterministic
tar writer and the `pkg_build.sh` package layout. Staged checksums must be
current and development metadata is excluded.

The generated PR adds `archive/community.applications-next-YYYY.MM.DD-x86_64-1.txz`
for the first build of the day, then `YYYY.MM.DDa`, `YYYY.MM.DDb`, etc.
After z, advance the date rather than using aa, which Unraid would treat as
older. The build date uses America/Toronto and never moves backwards behind
the latest dated `next` archive or the version in the installer on `next`. Releases have no `next-` in their names, so the two
never clash and each is versioned on its own. Servers save the download under the usual
name, `community.applications-YYYY.MM.DD-x86_64-1.txz`: `upgradepkg` reads the package
name from it, and would install a differently named file as a second package.

Every new merged source PR allocates a version, including merges without
payload changes. The installer has that version, the archive's MD5, and
next-channel download/update URLs. A `next-merge` XML comment records the
source merge that triggered the generated PR. A retry of that merge reuses the
current version when the payload is unchanged. Older archives remain untouched.
The installer on `master` is unchanged.

Each package gets its own entry at the top of the installer's change log. It is written
from the titles of the PRs merged since the last package, in the same words as the release
notes on `beta` (`scripts/release.py`), and skips merges that do not change what gets
installed. While the package PR is open its installer holds the entry: a later merge adds
its lines, moves the entry to the new version, and keeps edits made to it on the package
PR. Keep the entry's `###` version line, or the entry is written again from the titles.
Edits to earlier entries are not kept. Lines waiting in `plugins/CHANGES.md` on `next` go
into the entry first, and the package PR empties that file.
Reword a line on the package PR, not in that file, or the change can be listed twice. Keep
`plugins/CHANGES.md` from `next` when syncing `master`, whose copy can hold release notes. A release to `master` leaves out the entries from
`next`, which stay in the installer on `next` until someone removes them in a sync.

The generated changes are pushed to `automation/next-package`, which is never
a target of the `next` protection rule. The action creates a ready-for-review
PR targeting `next`, or updates that same PR if another source merge arrives
before it is merged. The description lists every PR merged since the last
package, using the `next-merge` marker in the installer on `next`. Stacked
PRs merged into a feature branch first are listed too, unless that branch was then
squashed or rebased into `next`, which drops their merge commits. Each run rebuilds
the list between `ca-next-package:start` and `ca-next-package:end` and keeps the
rest of the description. If the list cannot be built, the package is still
published and an existing list is left alone. Its publisher checks the diff against the triggering
merge: only the optional `ca.md5` change, one new TXZ, the installer, and
`plugins/CHANGES.md` may appear. An unexpected path fails before the bot branch is pushed. Updates use
a lease on the branch as it was when the job started, so an edit or a merge of
the package PR during the run fails the job instead of being lost. Re-run the job then.

From a source merge until the new package is pushed, the open package PR is on hold: its
title starts with `DON'T MERGE YET (rebuilding):` and it is a draft, which nobody can merge,
not even with the bypass. The hold starts once the first job runs, a few seconds after the
merge. It is lifted after the new package is published, unless `next` moved during the build;
then the run for the newer merge lifts it. If a run fails, the PR stays on hold and its title
says `DON'T MERGE YET (rebuild failed, re-run the action):`, or `not rebuilt` when the first
job could not tell which PR was merged. After a direct push to `next` a re-run does not help;
the next merged PR rebuilds the package. To lift the hold by hand, remove
the prefix from the title and mark the PR ready. Every rebuild ends with the PR ready, also
when a person had made it a draft.

On the package PR, `lint` also compares the contents of the TXZ with the source on `next`
(`scripts/check-next-package.py`). It fails after "Update branch" when the package was built
before the newest source change.

The PR's `lint`, `test` and `memory` checks must pass before a maintainer merges
it. Nothing merges automatically.

The required `lint` check rejects `.plg` changes in ordinary PRs to `next`, and
in stacked PRs so the problem shows before they reach `next`.
Only the same-repository `automation/next-package` PR opened by
`github-actions[bot]` may change a `.plg`; that PR must contain exactly one
new TXZ, the modified main installer, and optionally the modified `ca.md5` and
`plugins/CHANGES.md`.
The check reads every changed path from the PR file API and fails if the list
is incomplete. Because this workflow runs from the PR merge commit, a PR that
also changes the workflow or policy script can bypass this lint step. A `lint` pass
from a PR into `beta` or `master` can also count for the same commit in a PR into `next`,
although it skipped this rule. A trusted
policy check would need a workflow sourced outside the PR branch.

A source merge also returns an open promotion PR to draft before packaging. A
completed package merge is still promoted if packaging newer source fails.

When the generated package PR merges into `next`, the action recognizes its bot
author and branch and refreshes the draft `next` → `beta` promotion PR. It does not create
another package PR for the generated package merge.
Release tags are not changed.

The action uses `GITHUB_TOKEN` with `contents: write` and
`pull-requests: write`. The checkout retains that token for the generated
branch push and removes it during post-job cleanup. No branch-rule bypass is
needed. The repository must allow GitHub Actions to create pull requests.
Workflow-created PRs may require a maintainer to approve their CI runs under
GitHub's token-event rules. Queued runs reconcile against the checked-out
`next` head, including when a source and generated package merge overlap.
The action never merges a PR, resolves conflicts, approves reviews, or adds
challenge signoff.

A source merge push into `next` opens the checked package PR. Merging that PR
then adopts the current promotion PR. `workflow_dispatch` is also declared,
but GitHub only exposes manual dispatch after the workflow exists on the
default branch. No scheduled refresh is used. If beta changes independently,
the next package PR merge refreshes the comparison. A new promotion cycle starts
when the next package PR merges after the previous promotion is merged or closed.

CI selects GNU `md5sum` (named `gnumd5sum` on newer Ubuntu runners) to verify
compatibility with the appliance reader, including escaped filenames. It checks
the validator version rather than silently substituting an incompatible tool.

Validation: `tests.yml` runs every PHP, JavaScript, and Python test,
including `test_next_trigger.cjs`, `test_next_package_pr.py`,
`test_ca_md5.py`, `test_next_archive.py`, and `test_next_plugin.py`.
Regenerate locally with `python3 scripts/update-ca-md5.py`; validate without
writing with `python3 scripts/update-ca-md5.py --check`.
`scripts/refresh-ca-md5.sh` commits a refreshed manifest locally for the
generated PR; use the Python generator for local-only work.
`python3 scripts/build-next-archive.py` creates a local archive from committed
source without pushing. The workflow-only `scripts/refresh-next-archive.sh`
commits it locally, then `scripts/open-next-package-pr.sh` publishes the
generated branch and PR. The promotion-description script exports an optional
`dryRun` argument for previews with an injected GitHub client.
