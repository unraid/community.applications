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
	const entry = text.match(/<CHANGES>\n###(\S+)\n([\s\S]*?)\n(?=\n|###|<\/CHANGES>)/);
	if (!version || !entry) throw new Error('Could not read the version and change log from the installer.');
	if (entry[1] !== version) throw new Error(`The installer is ${version} but its newest change log entry is ${entry[1]}.`);
	// The installer is XML and its text is already escaped for Markdown, so undo one level only.
	const changes = entry[2].replace(/&lt;/g, '<').replace(/&gt;/g, '>').replace(/&amp;/g, '&').replace(/@/g, '&#64;');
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

// packaged: this run generated a package, so beta itself does not contain it yet.
module.exports = async function maintain({github, context, core, packaged, installer = 'plugins/community.applications.plg'}) {
	const {version, changes} = release(fs.readFileSync(installer, 'utf8'));
	const log = `### ${version}\n${changes}`;
	let status = `Package ${version} is included. Mark this PR ready to release it; it does not merge automatically.`;
	if (packaged) {
		const number = await upsert({github, context, core, head: PACKAGE_BRANCH, base: 'beta',
			title: 'build(beta): update package and installer', draft: false,
			intro: '## Summary\n\nThe generated release package for beta: the TXZ, the installer that points to it, and refreshed checksums. The source is already on beta.\n\nTo change the wording below, merge this PR first, then edit the change log in `plugins/community.applications.plg` on beta. Later packages keep those edits. Edits made on this branch are lost the next time it is generated.',
			section: `${START}\n## Change log\n\n${log}\n${END}`});
		status = `**Not ready to merge.** Merge package PR #${number} into beta first; it adds the TXZ and installer for ${version}.`;
	}
	const {data} = await github.rest.repos.compareCommitsWithBasehead({...context.repo, basehead: 'master...beta', per_page: 1});
	if (!data.ahead_by || !data.files.length) {
		core.info('Beta has nothing new for master.');
		return;
	}
	if (data.behind_by) {
		status += `\n\n**Master has ${data.behind_by} commit(s) that beta does not.** Merge master into beta with a PR first; master only accepts an up-to-date beta.`;
	}
	await upsert({github, context, core, head: 'beta', base: 'master', title: 'chore: promote beta to master', draft: true,
		intro: '## Summary\n\nPromote beta to master. If the `promote-from-beta` check has not started, approve its run or close and reopen this PR; GitHub holds checks on PRs opened by automation.',
		section: `${START}\n## Release ${version}\n\n${status}\n\n${log}\n${END}`});
};
module.exports.replaceSection = replaceSection;
module.exports.release = release;
module.exports.draft = draft;
