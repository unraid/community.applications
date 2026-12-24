const STATUS = 'protected-files';
// The actions, the scripts they run, and the settings of the bots that act on this repository.
const PROTECTED = /^(\.github\/|scripts\/|renovate\.json$|\.coderabbit\.yaml$)/;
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
			}
			state = changed.size ? 'failure' : 'success';
			description = changed.size ? `Needs an admin: changes ${[...changed].join(', ')}` : 'No protected files changed.';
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
			if (current?.state === state && current.description === description) continue;
			await github.rest.repos.createCommitStatus({...repo, sha, context: STATUS, state, description, target_url});
		} catch (error) {
			core.setFailed(`${numbers}: could not set the status: ${error.message}`);
		}
	}
};
