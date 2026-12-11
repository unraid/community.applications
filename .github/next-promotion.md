# Automatic next → beta promotion PR

`next-promotion-pr.yml` runs maintenance only after a PR merges into `next`
(or a manual dispatch). Opening/updating a PR runs validation, not publication.
A `push` to `next` starts the workflow, which checks GitHub's associated PRs for
that exact pushed SHA. Maintenance requires a merged PR targeting this repository's
`next` whose `merge_commit_sha` equals the pushed SHA. A separate read-only eligibility job checks this before entering publication concurrency, so direct pushes cannot replace a queued merge job. Direct pushes skip publication.
This supports merge, squash, and rebase PR merges, including fork PRs, using the
trusted push token. Unlike `pull_request_target`, the push trigger reads the
workflow from `next` and does not require it on the default branch. The job
always checks out trusted `next`, never a PR head. It creates a draft `next` → `beta` PR when there is a file difference,
or updates the existing PR. Duplicate events are serialized and an unchanged
body is not written again. Existing PR titles are preserved. Every maintenance run returns a ready promotion
PR to draft, including when its description is already current. This deliberately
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

Before refreshing the promotion description, the action regenerates the plugin
payload's `ca.md5`, then commits and pushes that file to `next` only if it changed.
Entries are sorted and use GNU `md5sum -c` format. The manifest excludes itself,
symlinks, macOS metadata, local `.claude` files, and `sftp-config.json`, matching
the package exclusions. Added and removed payload files are reflected in each run.
After committing refreshed checksums, the workflow builds the archive from the
**contents** of `source/community.applications`. Paths start at `./usr/...`, with
root:root ownership (UID/GID 0) and 0755 permissions, using the existing
deterministic tar writer and the `pkg_build.sh` package layout. Staged checksums
must be current and development metadata is excluded.

The post-merge job writes `archive/community.applications-YYYY.MM.DD-x86_64-1.txz`
for the first build of the day, then `YYYY.MM.DDa`, `YYYY.MM.DDb`, etc.
After z, advance the date rather than using aa, which Unraid would treat as older. The build date uses America/Toronto and
never moves backwards behind the latest dated archive.

Every new merged PR allocates a version, including merges without payload changes.
The same commit publishes `plugins/community.applications-next.plg` with that
version, the archive's MD5, and download/update URLs on `next`. It retains the
stable plugin's payload identity, settings paths, and changelog; it is the same
plugin on a different update channel, not a second side-by-side installation.
The original `plugins/community.applications.plg` remains unchanged.
The next installer's pre-install section first copies existing settings from
`/boot/config/plugins/community.applications` to `community.applications-next`,
then removes the original registered plugin. It restores settings to CA's existing
runtime path after removal. Backup or removal failures stop installation; later
next updates skip migration once the original registration is gone. CA resolves
the installed `-next.plg` registration for its version, changelog, and self-update
checks. The next URL is recognized as the same CA app-feed entry.

A `next-merge` XML comment records the triggering commit. A retry of that merge
or an ancestor reuses the current version when the payload is unchanged. Older
archives remain untouched. The local archive-only builder still deduplicates
unchanged payloads; per-merge revision allocation belongs to the workflow's
installer updater. The archive and installer are committed/pushed together so
an installer never references an archive that was left out of the push. The
promotion description is then calculated from the updated branch head.
Release tags are not changed.

The action uses `GITHUB_TOKEN` with `contents: write` and `pull-requests: write`.
The checkout retains that token for the checksum and archive pushes and removes it during
its post-job cleanup. The push never forces or bypasses branch rules. If another
push wins the race, this run fails safely. A newer merged PR queues maintenance
from a fresh checkout; a competing direct push instead requires rerunning the
failed merge workflow. Duplicate runs make no generated commit when checksums and the latest archive
are already current. Pushes using `GITHUB_TOKEN` do not trigger another workflow; description maintenance continues in the
same job.
The repository must allow GitHub Actions to create pull requests. It never
merges, resolves conflicts, approves reviews, or adds challenge signoff.
Workflow-created PRs may require a maintainer to approve their CI runs under
GitHub's token-event rules. The workflow has no PAT or external service dependency.

Once merged into `next`, the merge push activates this workflow and adopts the
current promotion PR. `workflow_dispatch` is also declared, but GitHub only
exposes manual dispatch after the workflow exists on the default branch.
No scheduled refresh is used: updates happen after PRs merge into `next`. If beta changes independently, the next such event refreshes the
comparison. A new promotion cycle is created when the next PR merges into `next` after
the previous promotion is merged or closed.

CI selects GNU `md5sum` (named `gnumd5sum` on newer Ubuntu runners) to verify
compatibility with the appliance reader, including escaped filenames. It checks
the validator version rather than silently substituting an incompatible tool.

Validation: `node --test tests/test_next_promotion.cjs tests/test_next_trigger.cjs` and
`python3 -m unittest discover -s tests -p test_ca_md5.py`, and
`python3 -m unittest discover -s tests -p test_next_archive.py`, and
`python3 -m unittest discover -s tests -p test_next_plugin.py`.
Regenerate locally with `python3 scripts/update-ca-md5.py`; validate without
writing with `python3 scripts/update-ca-md5.py --check`.
`scripts/refresh-ca-md5.sh` is the workflow publisher and pushes to `next`; use
the Python generator for local-only work. `python3 scripts/build-next-archive.py`
creates a local archive from committed source without pushing. The workflow-only
`scripts/refresh-next-archive.sh` publishes it. The promotion-description script
exports an optional `dryRun` argument for previews with an injected GitHub client.
