const test = require('node:test');
const assert = require('node:assert/strict');
const check = require('../scripts/check-protected-files.cjs');

// prs: [{number, sha, files, base, latest}], where files is a list of paths, file objects, or an Error.
async function run(prs, current = {}, postError) {
	const posted = {};
	const failures = [];
	const github = {
		async paginate(method, args) {
			assert.deepEqual([args.owner, args.repo], ['o', 'r']);
			const all = [];
			for (let page = 1; ; page++) {
				const items = await method({...args, page});
				all.push(...items);
				if (items.length < args.per_page) return all;
			}
		},
		rest: {
			pulls: {
				async list({state}) {
					assert.equal(state, 'open');
					return prs.map(({number, sha, base = 'next'}) => ({number, head: {sha}, base: {ref: base}}));
				},
				async get({pull_number}) {
					const {sha, base = 'next', latest} = prs.find(pr => pr.number === pull_number);
					return {data: {head: {sha}, base: {ref: base}, ...latest}};
				},
				listFiles: async ({pull_number, page, per_page}) => {
					const {files} = prs.find(pr => pr.number === pull_number);
					if (files instanceof Error) throw files;
					return files.slice((page - 1) * per_page, page * per_page).map(file => typeof file === 'string' ? {filename: file} : file);
				},
			},
			repos: {
				getCombinedStatusForRef: async ({ref}) => ({data: {statuses: current[ref] ? [{context: 'protected-files', ...current[ref]}] : []}}),
				createCommitStatus: async ({sha, context, state, description}) => {
					if (postError) throw postError;
					assert.equal(context, 'protected-files');
					assert.ok(description.length <= 140);
					posted[sha] = {state, description};
				},
			},
		},
	};
	await check({github, context: {repo: {owner: 'o', repo: 'r'}, serverUrl: 'https://example.invalid', runId: 1},
		core: {info() {}, setFailed: message => failures.push(message)}});
	return {posted, failures};
}

test('changing, adding, moving or deleting a protected file fails', async () => {
	const files = ['.github/workflows/a.yml', '.github/CODEOWNERS', 'scripts/a.sh', 'renovate.json', '.coderabbit.yaml',
		'subprocess.py', 're/__init__.py', 'json.so',
		{filename: 'docs/a.yml', previous_filename: '.github/workflows/a.yml'}, {filename: 'scripts/b.py', status: 'removed'}];
	const {posted} = await run(files.map((file, i) => ({number: i, sha: `s${i}`, files: ['source/a.php', file]})));
	for (const i of files.keys()) assert.equal(posted[`s${i}`].state, 'failure', JSON.stringify(files[i]));
	assert.match(posted.s0.description, /\.github\/workflows\/a\.yml/);
});

test('other files pass, also when their names look alike', async () => {
	const {posted, failures} = await run([{number: 1, sha: 'a', files: ['source/scripts/a.js', 'docs/.github/a', 'tests/renovate.json', 'plugins/a.plg', 'tests/test_a.py', 'source/a/__init__.py']}]);
	assert.equal(posted.a.state, 'success');
	assert.deepEqual(failures, []);
});

test('a PR that cannot be checked does not pass, and the others are still checked', async () => {
	const {posted, failures} = await run([
		{number: 1, sha: 'a', files: new Error('down')},
		{number: 2, sha: 'b', files: Array(3000).fill('source/a.php')},
		{number: 3, sha: 'c', files: ['source/a.php']},
	]);
	assert.deepEqual([posted.a.state, posted.b.state, posted.c.state], ['error', 'error', 'success']);
	assert.equal(failures.length, 2);
});

test('PRs that share a commit all need to be clean', async () => {
	const dirty = {number: 1, sha: 'a', files: ['.github/a']};
	const clean = {number: 2, sha: 'a', files: ['source/a.php']};
	for (const prs of [[dirty, clean], [clean, dirty]]) assert.equal((await run(prs)).posted.a.state, 'failure');
});

test('only a status that changed is posted again', async () => {
	const prs = [{number: 1, sha: 'a', files: ['.github/a']}];
	const {posted} = await run(prs);
	assert.deepEqual((await run(prs, posted)).posted, {});
	assert.equal((await run(prs, {a: {state: 'success', description: 'No protected files changed.'}})).posted.a.state, 'failure');
});

test('a protected file late in a long list is found', async () => {
	const files = [...Array(250).fill('source/a.php'), '.github/a'];
	assert.equal((await run([{number: 1, sha: 'a', files}])).posted.a.state, 'failure');
});

test('a PR into another branch can fail but never gets a pass to carry over', async () => {
	assert.deepEqual((await run([{number: 1, sha: 'a', base: 'topic', files: ['source/a.php']}])).posted, {});
	assert.equal((await run([{number: 1, sha: 'a', base: 'topic', files: ['.github/a']}])).posted.a.state, 'failure');
	for (const state of ['error', 'failure', 'success']) {
		const {posted} = await run([{number: 1, sha: 'a', base: 'topic', files: ['source/a.php']}], {a: {state, description: 'old'}});
		assert.equal(posted.a.state, 'pending');
	}
});

test('a PR that changes during the check gets no result', async () => {
	for (const latest of [{head: {sha: 'b'}}, {base: {ref: 'beta'}}]) {
		assert.deepEqual((await run([{number: 1, sha: 'a', files: ['source/a.php'], latest}])).posted, {});
	}
});

test('failing to set a status fails the run', async () => {
	const {failures} = await run([{number: 1, sha: 'a', files: ['source/a.php']}], {}, new Error('down'));
	assert.equal(failures.length, 1);
});
