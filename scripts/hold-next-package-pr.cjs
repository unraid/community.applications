// Keep the open package PR from being merged while its package does not hold everything on next.
// The title says why, and the draft state blocks the merge button, also for people who can bypass checks.
const {returnToDraft} = require('./maintain-next-promotion.cjs');
const BRANCH = 'automation/next-package';
const PREFIX = /^DON'T MERGE YET \([^)]*\): /;

async function findPackagePr(github, repo) {
	const open = await github.paginate(github.rest.pulls.list, {
		...repo, state: 'open', base: 'next', head: `${repo.owner}:${BRANCH}`, per_page: 100,
	});
	return open.find(pr => pr.user?.login === 'github-actions[bot]' && pr.head.ref === BRANCH &&
		pr.head.repo?.full_name === `${repo.owner}/${repo.repo}`);
}

async function setTitle({github, context}, pr, title) {
	if (pr.title !== title) await github.rest.pulls.update({...context.repo, pull_number: pr.number, title});
}

async function hold({github, context, core, why = 'rebuilding'}) {
	const pr = await findPackagePr(github, context.repo);
	if (!pr) {
		core.info('No open package PR to hold.');
		return;
	}
	await setTitle({github, context}, pr, `DON'T MERGE YET (${why}): ${pr.title.replace(PREFIX, '')}`);
	await returnToDraft(github, core, pr);
	core.info(`Package PR #${pr.number} is on hold: ${why}.`);
}

// Looks at the draft state and the title separately, so it also repairs a PR that was only half changed.
async function release({github, context, core}) {
	const pr = await findPackagePr(github, context.repo);
	if (!pr) {
		core.info('No open package PR to release.');
		return;
	}
	if (pr.draft) {
		const marked = await github.graphql(`mutation($id: ID!) {
			markPullRequestReadyForReview(input: {pullRequestId: $id}) { pullRequest { isDraft } }
		}`, {id: pr.node_id});
		if (marked.markPullRequestReadyForReview?.pullRequest?.isDraft !== false) {
			throw new Error(`GitHub did not confirm that package PR #${pr.number} is ready.`);
		}
	}
	await setTitle({github, context}, pr, pr.title.replace(PREFIX, ''));
	core.info(`Package PR #${pr.number} can be merged.`);
}

// After a package was published: a merge that arrived during the build still needs its own run.
async function settle({github, context, core, builtSha}) {
	const {data} = await github.rest.repos.getBranch({...context.repo, branch: 'next'});
	if (data.commit.sha === builtSha) return release({github, context, core});
	core.info(`next moved from ${builtSha} to ${data.commit.sha} during the build.`);
	// The build may just have opened this PR, after the newer merge looked for one to hold.
	return hold({github, context, core});
}

module.exports = {hold, settle};
