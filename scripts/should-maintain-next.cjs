// A push workflow is available on next even before it reaches the default branch.
module.exports = async function shouldMaintainNext({github, context}) {
  if (context.eventName === 'workflow_dispatch') return true;
  if (context.eventName !== 'push' || context.ref !== 'refs/heads/next' || context.payload.deleted) return false;
  const prs = await github.paginate(github.rest.repos.listPullRequestsAssociatedWithCommit, {
    ...context.repo,
    commit_sha: context.sha,
    per_page: 100,
  });
  return prs.some(pr => pr.merged_at && pr.base.ref === 'next' &&
    pr.base.repo.full_name.toLowerCase() === `${context.repo.owner}/${context.repo.repo}`.toLowerCase() &&
    pr.merge_commit_sha === context.sha);
};
