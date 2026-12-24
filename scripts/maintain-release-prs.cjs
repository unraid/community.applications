// Invoked by actions/github-script. PR text is data, never executable code.
const fs = require('node:fs');
const START = '<!-- ca-release:start -->';
const END = '<!-- ca-release:end -->';

function replaceSection(body, section) {
	body = body || '';
	const starts = body.split(START).length - 1;
	const ends = body.split(END).length - 1;
	if (!starts && !ends) return `${body.trimEnd()}${body ? '\n\n' : ''}${section}\n`;
	if (starts !== 1 || ends !== 1 || body.indexOf(END) < body.indexOf(START)) {
		throw new Error('PR description markers are malformed; refusing to overwrite notes.');
	}
	return body.slice(0, body.indexOf(START)) + section + body.slice(body.indexOf(END) + END.length);
}

async function upsert({github, context, core, head, title, intro, content}) {
	const repo = context.repo;
	const section = `${START}\n${content}\n${END}`;
	const {data: open} = await github.rest.pulls.list({...repo, state: 'open', base: 'master', head: `${repo.owner}:${head}`, per_page: 100});
	const pr = open[0];
	if (!pr) {
		const {data} = await github.rest.pulls.create({...repo, head, base: 'master', title, body: replaceSection(intro, section), draft: true});
		core.info(`Created PR #${data.number} from ${head}.`);
		return;
	}
	// New content needs a new look, also when the PR was already marked ready.
	if (!pr.draft) {
		await github.graphql('mutation($id: ID!) {convertPullRequestToDraft(input: {pullRequestId: $id}) {pullRequest {isDraft}}}', {id: pr.node_id});
	}
	await github.rest.pulls.update({...repo, pull_number: pr.number, title, body: replaceSection(pr.body, section)});
	core.info(`Updated PR #${pr.number} from ${head}.`);
}

// The pull requests behind everything beta has that master does not, oldest first.
async function pending({github, context}) {
	const repo = context.repo;
	const commits = new Map();
	for (let page = 1; ; page++) {
		const {data} = await github.rest.repos.compareCommitsWithBasehead({...repo, basehead: 'master...beta', per_page: 100, page});
		data.commits.forEach(commit => commits.set(commit.sha, commit.parents.length));
		if (data.commits.length < 100) break;
	}
	const closed = await github.paginate(github.rest.pulls.list, {...repo, state: 'closed', per_page: 100});
	return closed.filter(pr => {
		if (!pr.merged_at || !commits.has(pr.merge_commit_sha)) return false;
		if (pr.head.repo?.full_name !== pr.base.repo.full_name) return true;
		if (pr.head.ref.startsWith('automation/')) return false;
		// A promotion's merge commit brings its own pull requests. Squashed or rebased, only it is left to list.
		return !['next', 'beta'].includes(pr.head.ref) || commits.get(pr.merge_commit_sha) < 2;
	}).sort((a, b) => a.merged_at.localeCompare(b.merged_at) || a.number - b.number);
}

function listed(pr) {
	const title = pr.title.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/@/g, '&#64;');
	return `- #${pr.number}: ${title}`;
}

const CHECKS = 'If the `promote-from-beta` check has not started, approve its run or close and reopen this PR; GitHub holds checks on PRs opened by automation.';

async function releasePr(args) {
	const prs = await pending(args);
	await upsert({...args, head: 'automation/release', title: 'chore: release beta to master',
		intro: `## Summary\n\nEverything on beta that is not on master yet. Every merge into beta updates this PR and returns it to draft. Mark it ready for review when you want to release.\n\nEdit the release notes in \`plugins/CHANGES.md\` on this branch. Later merges keep your edits and only add lines. Merging this PR opens a second one with the TXZ and installer. If a package PR is already open, merge that first; otherwise lines you reword here may be released twice.\n\n${CHECKS}`,
		content: `## Pull requests merged into beta since master (${prs.length})\n\n${prs.map(listed).join('\n') || 'None found.'}`});
}

async function packagePr({installer = 'plugins/community.applications.plg', ...args}) {
	const text = fs.readFileSync(installer, 'utf8').replace(/\r\n/g, '\n');
	const version = text.match(/<!ENTITY version\s+"([^"]+)">/)?.[1];
	const entry = text.match(/<CHANGES>\n###(\S+)\n([\s\S]*?)(?=\n###|\n<\/CHANGES>)/);
	if (!version || entry?.[1] !== version) throw new Error('The installer version and its newest change log entry differ.');
	const changes = entry[2].trim().replace(/&lt;/g, '<').replace(/&gt;/g, '>').replace(/&amp;/g, '&').replace(/@/g, '&#64;');
	await upsert({...args, head: 'automation/package', title: `build: release ${version}`,
		intro: `## Summary\n\nThe TXZ for the source now on master, the installer that points to it, and an emptied \`plugins/CHANGES.md\`. Mark this PR ready for review when you want to publish. Merging it publishes the release and opens nothing further.\n\nYou can still edit the newest change log entry in \`plugins/community.applications.plg\` here. That file is XML, so write & as \`&amp;\`, < as \`&lt;\` and > as \`&gt;\`. Note that merging another release PR first rebuilds this branch and returns this PR to draft.\n\n${CHECKS}`,
		content: `## ${version}\n\n${changes}`});
}

module.exports = {releasePr, packagePr, pending, replaceSection};
