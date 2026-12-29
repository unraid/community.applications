const STATUS = 'protected-files';
const BRANCHES = ['master', 'beta', 'next'];
// The actions, the scripts they run, the tests, and the settings of the bots that act on this repository.
// Python started in the top folder can load modules from there instead of its own.
const PROTECTED = /^(\.github(\/|$)|scripts(\/|$)|tests(\/|$)|renovate\.json$|\.coderabbit\.yaml$|([^/]+\/__init__)?[^/]*\.(py|pyc|so)$)/;
// New files that only add tests need no admin. Changing, moving or deleting one does. Python needs the test_ prefix,
// and other file types are not listed, because a new one can replace a module or setting that existing tests load.
const NEW_TEST = /^tests\/([^/]+\.(php|cjs)|test_[^/]+\.(js|py)|fixtures\/.+)$/;
// The checksums, installers and packages. On beta only the PRs that the release action opens may change them.
// On next that rule is only for installers, and the package action's PR may change them.
const RELEASE = /(^|\/)ca\.md5$|\.(plg|txz)$/i;
const INSTALLER = /\.plg$/i;
const RELEASE_RULES = {
	beta: {files: RELEASE, action: 'release', branches: ['automation/release', 'automation/package']},
	next: {files: INSTALLER, action: 'package', branches: ['automation/next-package']},
};
// Links to files and folders, and to other repositories.
const LINKS = ['120000', '160000'];

// Set the status of every open PR. A PR that could not be checked keeps no passing status.
module.exports = async ({github, context, core}) => {
	const {repo} = context;
	const target_url = `${context.serverUrl}/${repo.owner}/${repo.repo}/actions/runs/${context.runId}`;

	// A person can use an action's branch name, so its author and repository count too.
	function fromAction(pr, branches) {
		return pr.user?.login === 'github-actions[bot]' && branches.includes(pr.head.ref)
			&& pr.head.repo?.full_name === pr.base.repo.full_name;
	}

	// A link in the top folder can stand in for any protected file.
	const needsAdmin = ({path, mode}) => PROTECTED.test(path) || (LINKS.includes(mode) && !path.includes('/'));

	// The protected and release files of a commit.
	async function protectedFiles(sha) {
		const {data} = await github.rest.git.getTree({...repo, tree_sha: sha, recursive: '1'});
		if (data.truncated) throw new Error('Too many files to check.');
		return new Map(data.tree
			.filter(file => file.type !== 'tree' && (needsAdmin(file) || RELEASE.test(file.path)))
			.map(file => [file.path, {id: `${file.mode} ${file.sha}`, admin: needsAdmin(file), link: LINKS.includes(file.mode)}]));
	}

	// Compares fixed commits, because the PR's own file list changes with every push.
	async function changedFiles(base, sha) {
		const {data} = await github.rest.repos.compareCommitsWithBasehead({...repo, basehead: `${base}...${sha}`, per_page: 1});
		const [before, after, target] = await Promise.all([data.merge_base_commit.sha, sha, data.base_commit.sha].map(protectedFiles));
		// After merges in both directions the merge base can lack a test that the target branch already has.
		const isNewTest = path => NEW_TEST.test(path) && !before.has(path) && !after.get(path).link
			&& (!target.has(path) || target.get(path).id === after.get(path).id);
		return [...new Set([...before.keys(), ...after.keys()])].sort()
			.filter(path => before.get(path)?.id !== after.get(path)?.id)
			.map(path => ({path, admin: !isNewTest(path) && (before.get(path)?.admin || after.get(path)?.admin)}))
			.filter(({path, admin}) => admin || RELEASE.test(path));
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
			const release = new Set();
			const actions = new Set();
			let moved = false;
			for (const pr of group) {
				const rule = RELEASE_RULES[pr.base.ref];
				for (const {path, admin} of await changedFiles(pr.base.ref, sha)) {
					if (admin) changed.add(path);
					else if (rule?.files.test(path) && !fromAction(pr, rule.branches)) {
						release.add(path);
						actions.add(rule.action);
					}
				}
				const {data: latest} = await github.rest.pulls.get({...repo, pull_number: pr.number});
				moved ||= latest.head.sha !== sha || latest.base.ref !== pr.base.ref;
			}
			if (moved) {
				core.info(`${numbers}: changed during the check; the run for that change decides.`);
				continue;
			}
			if (release.size || changed.size) {
				state = 'failure';
				// Kinds only: many long paths would push the protected files out of the description.
				const kinds = new Set([...release].map(path => path.match(RELEASE)[0].replace('/', '').toLowerCase()));
				if (release.size) core.info(`${numbers}: release files: ${[...release].join(', ')}. If this PR did not change them, its branch started from another one, such as master. To move a PR into beta: git rebase --onto origin/beta origin/master`);
				description = [
					release.size && `Only the ${[...actions].sort().join(' or ')} action may change ${[...kinds].sort().reverse().join(', ')}`,
					changed.size && `Needs an admin: changes ${[...changed].join(', ')}`,
				].filter(Boolean).join('. ');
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
