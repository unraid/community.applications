# Automatic next → beta promotion PR

`next-promotion-pr.yml` runs after pushes to `next` and after PRs merge into
`next`. It creates a draft `next` → `beta` PR when there is a file difference,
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
After the checksum commit, the action builds an XZ-compressed tar snapshot under
`archive/community.applications-2026.11.22-x86_64-1.txz`, retaining next's
existing fixed version. Source changes always replace this same archive; the
action never advances the filename's date or adds suffixes. The latest source
commit timestamp is used only for deterministic tar entry timestamps. Full
checkout history keeps identical rebuilds stable across non-source commits.

The archive contains the **contents** of `source/community.applications`, so
installed paths begin at `./usr/` rather than `source/` or `community.applications/`.
It reuses `create-reproducible-tar.py` to set every file/directory to `0755` and
`root:root` (UID/GID 0), matching `pkg_build.sh` and Slackware/Unraid installation.
Mac/dev metadata is excluded and the staged manifest must already be current.

Only the generated archive is committed and pushed. Repeated events rebuild and compare
bytes but do not rewrite identical snapshots. Source changes on any date replace the fixed archive. Other historical archive
files remain untouched. A different or corrupt fixed archive is regenerated. No release plugin version, archive URL, or release tag is
changed. The promotion description is then calculated from the updated branch head.

The action uses `GITHUB_TOKEN` with `contents: write` and `pull-requests: write`.
The checkout retains that token for the checksum and archive pushes and removes it during
its post-job cleanup. The push never forces or bypasses branch rules. If another
push wins the race, this run fails safely and that update's queued maintenance
run regenerates from a fresh checkout. Duplicate runs make no generated commit when the checksums and archive are
already current. Bot pushes made with `GITHUB_TOKEN` do not
recursively trigger this push workflow; description maintenance continues in the
same job.
The repository must allow GitHub Actions to create pull requests. It never
merges, resolves conflicts, approves reviews, or adds challenge signoff.
Workflow-created PRs may require a maintainer to approve their CI runs under
GitHub's token-event rules. The workflow has no PAT or external service dependency.

Once merged into `next`, the merge push activates this workflow and adopts the
current promotion PR. `workflow_dispatch` is also declared, but GitHub only
exposes manual dispatch after the workflow exists on the default branch.
No scheduled refresh is used: updates happen when `next` changes or receives a
merged PR. If beta changes independently, the next such event refreshes the
comparison. A new promotion cycle is created on the next change to `next` after
the previous promotion is merged or closed.

CI selects GNU `md5sum` (named `gnumd5sum` on newer Ubuntu runners) to verify
compatibility with the appliance reader, including escaped filenames. It checks
the validator version rather than silently substituting an incompatible tool.

Validation: `node --test tests/test_next_promotion.cjs` and
`python3 -m unittest discover -s tests -p test_ca_md5.py`, and
`python3 -m unittest discover -s tests -p test_next_archive.py`.
Regenerate locally with `python3 scripts/update-ca-md5.py`; validate without
writing with `python3 scripts/update-ca-md5.py --check`.
`scripts/refresh-ca-md5.sh` is the workflow publisher and pushes to `next`; use
the Python generator for local-only work. Build a local archive from committed
source with `python3 scripts/build-next-archive.py`; this does not push.
`scripts/refresh-next-archive.sh` publishes that archive to `next` and is intended
only for the workflow. The promotion-description JavaScript exports an optional
`dryRun` argument for read-only previews with an injected GitHub client.
