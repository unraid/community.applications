// Invoked by actions/github-script. PR text is data, never executable code.
const fs = require('node:fs');
const START = '<!-- ca-beta-release:start -->';
const END = '<!-- ca-beta-release:end -->';
const PACKAGE_BRANCH = 'automation/beta-package';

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

// The newest change log entry in the installer, exactly as Unraid will show it.
function release(installer) {
	const text = installer.replace(/\r\n/g, '\n');
	const version = text.match(/<!ENTITY version\s+"([^"]+)">/)?.[1];
	const entry = text.match(/<CHANGES>\n###(\S+)\n([\s\S]*?)(?=\n###|\n<\/CHANGES>)/);
	if (!version || !entry) throw new Error('Could not read the version and change log from the installer.');
	if (entry[1] !== version) throw new Error(`The installer is ${version} but its newest change log entry is ${entry[1]}.`);
	// The installer is XML and its text is already escaped for Markdown, so undo one level only.
	const changes = entry[2].trim().replace(/&lt;/g, '<').replace(/&gt;/g, '>').replace(/&amp;/g, '&').replace(/@/g, '&#64;');
	return {version, changes};
}

async function findPull(github, repo, head, base) {
	const {data} = await github.rest.pulls.list({...repo, state: 'open', base, head: `${repo.owner}:${head}`, per_page: 100});
	return data[0];
}

async function toDraft(github, pr) {
	if (pr.draft) return;
	await github.graphql(`mutation($id: ID!) {
		convertPullRequestToDraft(input: {pullRequestId: $id}) { pullRequest { isDraft } }
	}`, {id: pr.node_id});
}

// Runs before packaging, so a failed run cannot leave the release looking ready.
async function draft({github, context}) {
	const pr = await findPull(github, context.repo, 'beta', 'master');
	if (pr) await toDraft(github, pr);
}

async function upsert({github, context, core, head, base, title, intro, section, draft}) {
	const repo = context.repo;
	const pr = await findPull(github, repo, head, base);
	if (!pr) {
		const {data} = await github.rest.pulls.create({...repo, head, base, title, draft, body: replaceSection(intro, section)});
		core.info(`Created PR #${data.number} (${head} to ${base}).`);
		return data.number;
	}
	const body = replaceSection(pr.body, section);
	if (body !== pr.body) await github.rest.pulls.update({...repo, pull_number: pr.number, body});
	core.info(`Updated PR #${pr.number} (${head} to ${base}).`);
	return pr.number;
}

// Everything beta has that master does not, with the pull requests it came from, oldest first.
async function pending({github, context}) {
	const repo = context.repo;
	const fullName = `${repo.owner}/${repo.repo}`;
	const commits = new Set();
	let first;
	for (let page = 1; ; page++) {
		const {data} = await github.rest.repos.compareCommitsWithBasehead({...repo, basehead: 'master...beta', per_page: 100, page});
		first = first || data;
		data.commits.forEach(commit => commits.add(commit.sha));
		if (data.commits.length < 100) break;
	}
	const found = new Map();
	for (const sha of commits) {
		const associated = await github.paginate(github.rest.repos.listPullRequestsAssociatedWithCommit, {...repo, commit_sha: sha, per_page: 100});
		for (const pr of associated) {
			const own = pr.head.repo?.full_name === fullName;
			// Generated packages and promotions only carry other pull requests.
			const carrier = own && (pr.head.ref.startsWith('automation/') || ['next', 'beta'].includes(pr.head.ref));
			if (pr.merged_at && !carrier && pr.base.repo.full_name === fullName && commits.has(pr.merge_commit_sha)) found.set(pr.number, pr);
		}
	}
	const prs = [...found.values()].sort((a, b) => a.merged_at.localeCompare(b.merged_at) || a.number - b.number);
	return {hasChanges: first.ahead_by > 0 && first.files.length > 0, behind: first.behind_by, prs};
}

function listed(pr) {
	const title = pr.title.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/@/g, '&#64;');
	return `- #${pr.number}: ${title}`;
}

// packaged: this run generated a package, so beta itself does not contain it yet.
module.exports = async function maintain({github, context, core, packaged, installer = 'plugins/community.applications.plg'}) {
	const {version, changes} = release(fs.readFileSync(installer, 'utf8'));
	const log = `### ${version}\n${changes}`;
	let status = `Package ${version} is included. Mark this PR ready to release it; it does not merge automatically.`;
	if (packaged) {
		const number = await upsert({github, context, core, head: PACKAGE_BRANCH, base: 'beta',
			title: 'build(beta): update package and installer', draft: false,
			intro: '## Summary\n\nThe generated release package for beta: the TXZ, the installer that points to it, and refreshed checksums. The source is already on beta.\n\nThe change log is a draft made from the titles of the merged PRs. Edit it in `plugins/community.applications.plg` on this branch, or on beta after merging. Later merges into beta keep your edits and only add new lines. If you edit it here, the copy below catches up on the next run.',
			section: `${START}\n## Change log\n\n${log}\n${END}`});
		status = `**Not ready to merge.** Merge package PR #${number} into beta first; it adds the TXZ and installer for ${version}.`;
	}
	const {hasChanges, behind, prs} = await pending({github, context});
	if (!hasChanges) {
		core.info('Beta has nothing new for master.');
		return;
	}
	if (behind) {
		status += `\n\n**Master has ${behind} commit(s) that beta does not.** Merge master into beta with a PR first; master only accepts an up-to-date beta.`;
	}
	await upsert({github, context, core, head: 'beta', base: 'master', title: 'chore: promote beta to master', draft: true,
		intro: '## Summary\n\nPromote beta to master. If the `promote-from-beta` check has not started, approve its run or close and reopen this PR; GitHub holds checks on PRs opened by automation.',
		section: `${START}\n## Release ${version}\n\n${status}\n\n${log}\n\n## Pull requests merged into beta since master (${prs.length})\n\n${prs.map(listed).join('\n') || 'None found.'}\n${END}`});
};
module.exports.replaceSection = replaceSection;
module.exports.release = release;
module.exports.draft = draft;
module.exports.pending = pending;
