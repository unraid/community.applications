// A push workflow is available on next even before it reaches the default branch.
module.exports = async function shouldMaintainNext({github, context}) {
  if (!['push', 'workflow_dispatch'].includes(context.eventName) ||
      context.ref !== 'refs/heads/next' || context.payload.deleted) return 'none';
  const prs = await github.paginate(github.rest.repos.listPullRequestsAssociatedWithCommit, {
    ...context.repo,
    commit_sha: context.sha,
    per_page: 100,
  });
  const fullName = `${context.repo.owner}/${context.repo.repo}`.toLowerCase();
  const merged = prs.find(pr => pr.merged_at && pr.base.ref === 'next' &&
    pr.base.repo.full_name.toLowerCase() === fullName && pr.merge_commit_sha === context.sha);
  if (!merged) return 'none';
  return merged.user?.login === 'github-actions[bot]' &&
    merged.head?.ref === 'automation/next-package' &&
    merged.head.repo?.full_name.toLowerCase() === fullName ? 'promotion' : 'package';
};
