const STATUS = 'protected-files';
const BRANCHES = ['master', 'beta', 'next'];
// The actions, the scripts they run, and the settings of the bots that act on this repository.
// Python started in the top folder can load modules from there instead of its own.
const PROTECTED = /^(\.github(\/|$)|scripts(\/|$)|renovate\.json$|\.coderabbit\.yaml$|([^/]+\/__init__)?[^/]*\.(py|pyc|so)$)/;
// Links to files and folders, and to other repositories.
const LINKS = ['120000', '160000'];

// Set the status of every open PR. A PR that could not be checked keeps no passing status.
module.exports = async ({github, context, core}) => {
	const {repo} = context;
	const target_url = `${context.serverUrl}/${repo.owner}/${repo.repo}/actions/runs/${context.runId}`;

	// The protected files of a commit. A link in the top folder can stand in for any of them.
	async function protectedFiles(sha) {
		const {data} = await github.rest.git.getTree({...repo, tree_sha: sha, recursive: '1'});
		if (data.truncated) throw new Error('Too many files to check.');
		return new Map(data.tree
			.filter(({path, type, mode}) => type !== 'tree' && (PROTECTED.test(path) || (LINKS.includes(mode) && !path.includes('/'))))
			.map(({path, mode, sha}) => [path, `${mode} ${sha}`]));
	}

	// Compares fixed commits, because the PR's own file list changes with every push.
	async function changedFiles(base, sha) {
		const {data} = await github.rest.repos.compareCommitsWithBasehead({...repo, basehead: `${base}...${sha}`, per_page: 1});
		const [before, after] = await Promise.all([data.merge_base_commit.sha, sha].map(protectedFiles));
		return [...new Set([...before.keys(), ...after.keys()])].filter(path => before.get(path) !== after.get(path)).sort();
	}

	// A status belongs to a commit, so PRs that share one are judged together.
	const commits = new Map();
	for (const pr of await github.paginate(github.rest.pulls.list, {...repo, state: 'open', per_page: 100})) {
		commits.set(pr.head.sha, [...(commits.get(pr.head.sha) || []), pr]);
	}
	for (const [sha, group] of commits) {
		const numbers = group.map(pr => `#${pr.number}`).join(', ');
		const intoMain = group.filter(pr => BRANCHES.includes(pr.base.ref));
		let state, description;
		try {
			const changed = new Set();
			let moved = false;
			for (const pr of group) {
				for (const path of await changedFiles(pr.base.ref, sha)) changed.add(path);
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
			} else if (intoMain.length === group.length) {
				state = 'success';
				description = 'No protected files changed.';
			} else {
				// A pass here would still count after the PR is pointed at one of the main branches.
				state = 'pending';
				description = 'No protected files changed, but a PR with this commit goes into another branch.';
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
			// Where the check is not needed, a new pending status would only look like a check that hangs.
			if (!current && state === 'pending' && !intoMain.length) continue;
			if (current?.state === state && current.description === description) continue;
			await github.rest.repos.createCommitStatus({...repo, sha, context: STATUS, state, description, target_url});
		} catch (error) {
			core.setFailed(`${numbers}: could not set the status: ${error.message}`);
		}
	}
};
