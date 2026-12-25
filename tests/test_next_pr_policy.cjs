// The policy runs from inside its workflow file, so this test takes the script from there.
const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

const workflow = fs.readFileSync(path.join(__dirname, '../.github/workflows/next-pr-policy.yml'), 'utf8');
const script = workflow.split(/ script: \|\r?\n/)[1].replace(/^ {12}/gm, '');
const AsyncFunction = (async () => {}).constructor;

const installer = {filename: 'plugins/community.applications.plg', status: 'modified'};
const archive = {filename: 'archive/community.applications-next-2026.12.25-x86_64-1.txz', status: 'added'};
const manifest = {filename: 'source/community.applications/usr/local/emhttp/plugins/community.applications/ca.md5', status: 'modified'};
const notes = {filename: 'plugins/CHANGES.md', status: 'modified'};

async function check(files, user = 'github-actions[bot]') {
	const repo = {full_name: 'unraid/community.applications'};
	const pr = {state: 'open', changed_files: files.length, user: {login: user},
		base: {ref: 'next', repo}, head: {ref: 'automation/next-package', sha: 'a', repo}};
	let status;
	const github = {
		paginate: async () => files,
		rest: {
			pulls: {get: async () => ({data: pr})},
			repos: {createCommitStatus: async args => { status = args; }},
		},
	};
	const context = {eventName: 'pull_request_target', payload: {pull_request: {number: 1}},
		repo: {owner: 'unraid', repo: 'community.applications'}};
	await new AsyncFunction('github', 'context', script)(github, context).catch(() => {});
	return `${status.state}: ${status.description}`;
}

test('the generated package PR passes, with or without emptied release notes', async () => {
	assert.match(await check([installer, archive]), /^success/);
	assert.match(await check([installer, archive, manifest, notes]), /^success/);
});

test('anything else in a PR that changes the installer fails', async () => {
	assert.match(await check([installer, archive, {...notes, status: 'removed'}]), /^failure: Unexpected file/);
	assert.match(await check([installer, archive, {...notes, filename: 'plugins/OTHER.md'}]), /^failure: Unexpected file/);
	assert.match(await check([installer, notes]), /^failure: .*add one TXZ/);
	assert.match(await check([installer, archive, notes], 'someone'), /^failure: Only the generated package PR/);
});
