const STATUS = 'pr-title';
// Keep this list the same as the one in CONTRIBUTING.md.
const TYPES = ['feat', 'fix', 'docs', 'test', 'refactor', 'perf', 'style', 'ci', 'build', 'chore', 'revert'];
const FORMAT = new RegExp(`^(?:${TYPES.join('|')})(?:\\([^()]+\\))?!?: +(\\S.*)$`);
// PR numbers and then a branch name at the end. They do not say what changes, so they do not count as words.
// Anyone can write a title. Without (?!\d) a crafted one takes hours to match.
const DROPPED = [/\s*\((?:(?:[\w.-]+\/[\w.-]+)?#\d+(?!\d)(?:,\s*)?)+\)/g, /\s*\((?:beta|next)\)\s*$/];

// Says what is wrong with a title, or nothing when it is fine.
function problem(title) {
	const match = title.match(FORMAT);
	if (!match) return `Start the title with a lowercase type, such as "fix: ". Types: ${TYPES.join(', ')}`;
	const text = DROPPED.reduce((rest, part) => rest.replace(part, ''), match[1]).trim();
	// GitHub cuts off a long commit subject like this when it fills in the title.
	if (text.endsWith('…')) return 'The title is cut off. Shorten it so that it is complete';
	if (!/\s/.test(text)) return 'Say what changes for the user after the type, in more than one word';
}

// Set the status of every open PR, whatever branch it goes into.
module.exports = async ({github, context, core}) => {
	const {repo} = context;
	const target_url = `${context.serverUrl}/${repo.owner}/${repo.repo}/actions/runs/${context.runId}`;

	// A status belongs to a commit, so PRs that share one are judged together.
	const commits = new Map();
	for (const pr of await github.paginate(github.rest.pulls.list, {...repo, state: 'open', per_page: 100})) {
		commits.set(pr.head.sha, [...(commits.get(pr.head.sha) || []), pr]);
	}
	for (const [sha, group] of commits) {
		const numbers = group.map(pr => `#${pr.number}`).join(', ');
		const bad = group.find(pr => problem(pr.title));
		const state = bad ? 'failure' : 'success';
		let description = bad ? problem(bad.title) : 'The title follows CONTRIBUTING.md.';
		if (bad && group.length > 1) description = `#${bad.number}: ${description}`;
		if (description.length > 140) description = `${description.slice(0, 137)}...`;
		core.info(`${numbers}: ${description}`);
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
module.exports.problem = problem;
module.exports.TYPES = TYPES;
