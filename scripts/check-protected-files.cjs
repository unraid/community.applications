const STATUS = 'protected-files';
const BRANCHES = ['master', 'beta', 'next'];
// The actions, the scripts they run, and the settings of the bots that act on this repository.
// Python started in the top folder can load modules from there instead of its own.
const PROTECTED = /^(\.github\/|scripts\/|renovate\.json$|\.coderabbit\.yaml$|([^/]+\/__init__)?[^/]*\.(py|pyc|so)$)/;
// GitHub lists no more files than this for a PR.
const FILE_LIMIT = 3000;

// Set the status of every open PR. A PR that could not be checked keeps no passing status.
module.exports = async ({github, context, core}) => {
	const {repo} = context;
	const target_url = `${context.serverUrl}/${repo.owner}/${repo.repo}/actions/runs/${context.runId}`;
	const prs = await github.paginate(github.rest.pulls.list, {...repo, state: 'open', per_page: 100});

	// A status belongs to a commit, so PRs that share one are judged together.
	const commits = new Map();
	for (const pr of prs) {
		commits.set(pr.head.sha, [...(commits.get(pr.head.sha) || []), pr]);
	}
	for (const [sha, group] of commits) {
		const numbers = group.map(pr => `#${pr.number}`).join(', ');
		let state, description;
		let moved = false;
		try {
			const changed = new Set();
			for (const pr of group) {
				const files = await github.paginate(github.rest.pulls.listFiles, {...repo, pull_number: pr.number, per_page: 100});
				if (files.length >= FILE_LIMIT) throw new Error('Too many changed files to check.');
				for (const {filename, previous_filename} of files) {
					for (const path of [filename, previous_filename]) {
						if (path && PROTECTED.test(path)) changed.add(path);
					}
				}
				const {data: latest} = await github.rest.pulls.get({...repo, pull_number: pr.number});
				moved ||= latest.head.sha !== sha || latest.base.ref !== pr.base.ref;
			}
			if (moved) {
				core.info(`${numbers}: changed during the check; the run for that change decides.`);
				continue;
			}
			if (changed.size) {
				state = 'failure';
				description = `Needs an admin: changes ${[...changed].join(', ')}`;
			} else if (group.some(pr => BRANCHES.includes(pr.base.ref))) {
				state = 'success';
				description = 'No protected files changed.';
			} else {
				// A pass here would still count after the PR is pointed at one of the main branches.
				state = 'pending';
				description = 'No protected files changed. Passes only for PRs into master, beta or next.';
			}
			core.info(`${numbers}: ${description}`);
		} catch (error) {
			state = 'error';
			description = `Could not check the files: ${error.message}`;
			core.setFailed(`${numbers}: ${description}`);
		}
		if (description.length > 140) description = `${description.slice(0, 137)}...`;
		try {
			const {data} = await github.rest.repos.getCombinedStatusForRef({...repo, ref: sha, per_page: 100});
			const current = data.statuses.find(status => status.context === STATUS);
			// Pending only replaces an older result; otherwise it would look like a check that hangs.
			if (!current && state === 'pending') continue;
			if (current?.state === state && current.description === description) continue;
			await github.rest.repos.createCommitStatus({...repo, sha, context: STATUS, state, description, target_url});
		} catch (error) {
			core.setFailed(`${numbers}: could not set the status: ${error.message}`);
		}
	}
};
