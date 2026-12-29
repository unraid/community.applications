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

async function hold({github, context, core, why = 'rebuilding', keepWarning = false}) {
	const pr = await findPackagePr(github, context.repo);
	if (!pr) {
		core.info('No open package PR to hold.');
		return;
	}
	try {
		if (!keepWarning || !PREFIX.test(pr.title)) await setTitle({github, context}, pr, `DON'T MERGE YET (${why}): ${pr.title.replace(PREFIX, '')}`);
	} finally {
		// The draft state is what blocks a merge, so a refused title must not prevent it.
		await returnToDraft(github, core, pr);
	}
	core.info(`Package PR #${pr.number} is on hold.`);
}

// Looks at the draft state and the title separately, so it also repairs a PR that was only half changed.
async function release({github, context, core}) {
	let pr = await findPackagePr(github, context.repo);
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
		// Someone can have edited the title in the meantime.
		pr = await findPackagePr(github, context.repo) || pr;
	}
	await setTitle({github, context}, pr, pr.title.replace(PREFIX, ''));
	core.info(`Package PR #${pr.number} can be merged.`);
}

// After a package was published: a merge that arrived during the build still needs its own run.
async function settle({github, context, core, builtSha}) {
	const current = async () => (await github.rest.repos.getBranch({...context.repo, branch: 'next'})).data.commit.sha === builtSha;
	if (await current()) {
		await release({github, context, core});
		// A newer merge can have put its hold in place just before the release removed it.
		if (await current()) return;
	}
	core.info(`next has moved on from ${builtSha}.`);
	// The build may just have opened this PR, after the newer merge looked for one to hold.
	// Otherwise that run already gave the title a warning, which can be that nothing rebuilds it.
	return hold({github, context, core, keepWarning: true});
}

module.exports = {hold, settle};
