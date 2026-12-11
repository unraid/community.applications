# Automatic next → beta promotion PR

`next-promotion-pr.yml` runs after pushes to `next` and after PRs merge into
`next`. It creates a non-draft `next` → `beta` PR when there is a file difference,
or updates the existing PR. Duplicate events are serialized and an unchanged
body is not written again. Existing PR titles and draft status are preserved.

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

The action uses `GITHUB_TOKEN` with `contents: read` and `pull-requests: write`.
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

Validation: `node --test tests/test_next_promotion.cjs`. The script exports an
optional `dryRun` argument for read-only previews with an injected GitHub client.
