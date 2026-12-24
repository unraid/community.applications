const test = require('node:test');
const assert = require('node:assert/strict');
const check = require('../scripts/check-protected-files.cjs');

const BEFORE = {'.github/a': '1', 'scripts/a.sh': '1', 'source/a.php': '1', 'docs/a': '1'};

// prs: [{number, sha, files, base, latest}]. files maps each changed path to its new content,
// to null when deleted, or to {mode} for a link; or it is an Error.
async function run(prs, current = {}, {postError, truncated} = {}) {
	const posted = {};
	const failures = [];
	const tree = files => Object.entries(files).filter(([, value]) => value !== null)
		.map(([path, value]) => ({path, type: 'blob', mode: value.mode || '100644', sha: value.mode ? 'link' : value}));
	const github = {
		async paginate(method, args) {
			assert.equal(method, github.rest.pulls.list);
			assert.equal(args.state, 'open');
			return (await method(args)).data;
		},
		rest: {
			pulls: {
				list: async () => ({data: prs.map(({number, sha, base = 'next'}) => ({number, head: {sha}, base: {ref: base}}))}),
				async get({pull_number}) {
					const {sha, base = 'next', latest} = prs.find(pr => pr.number === pull_number);
					return {data: {head: {sha}, base: {ref: base}, ...latest}};
				},
			},
			git: {
				async getTree({tree_sha, recursive}) {
					assert.equal(recursive, '1');
					if (tree_sha === 'before') return {data: {tree: tree(BEFORE)}};
					const {files} = prs.find(pr => pr.sha === tree_sha);
					if (files instanceof Error) throw files;
					return {data: {truncated, tree: tree({...BEFORE, ...files})}};
				},
			},
			repos: {
				async compareCommitsWithBasehead({basehead}) {
					assert.ok(prs.some(({sha, base = 'next'}) => basehead === `${base}...${sha}`), basehead);
					return {data: {merge_base_commit: {sha: 'before'}}};
				},
				getCombinedStatusForRef: async ({ref}) => ({data: {statuses: current[ref] ? [{context: 'protected-files', ...current[ref]}] : []}}),
				createCommitStatus: async ({owner, repo, sha, context, state, description}) => {
					if (postError) throw postError;
					assert.deepEqual([owner, repo, context], ['o', 'r', 'protected-files']);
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

const CLEAN = {'source/a.php': '2'};
const DIRTY = {'.github/a': '2'};

test('changing, adding, moving or deleting a protected file fails', async () => {
	const cases = [DIRTY, {'.github/workflows/new.yml': '1'}, {'scripts/a.sh': null}, {'scripts/a.sh': null, 'docs/a.sh': '1'},
		{'renovate.json': '1'}, {'.coderabbit.yaml': '1'}, {'subprocess.py': '1'}, {'re/__init__.py': '1'}, {'json.so': '1'},
		{'.github/a': {mode: '120000'}}, {scripts: {mode: '120000'}}];
	const {posted} = await run(cases.map((files, i) => ({number: i, sha: `s${i}`, files: {...CLEAN, ...files}})));
	for (const i of cases.keys()) assert.equal(posted[`s${i}`].state, 'failure', JSON.stringify(cases[i]));
	assert.match(posted.s0.description, /changes \.github\/a$/);
});

test('a link in the top folder fails, because it can stand in for a protected file', async () => {
	for (const mode of ['120000', '160000']) {
		const {posted} = await run([{number: 1, sha: 'a', files: {subprocess: {mode}, 'source/evil/__init__.py': '1'}}]);
		assert.equal(posted.a.state, 'failure');
	}
});

test('other files pass, also when their names look alike', async () => {
	const files = {...CLEAN, 'source/scripts/a.js': '1', 'docs/.github/a': '1', 'tests/renovate.json': '1', 'scripts.md': '1',
		'tests/test_a.py': '1', 'source/a/__init__.py': '1', 'source/link': {mode: '120000'}, 'docs/a': null};
	const {posted, failures} = await run([{number: 1, sha: 'a', files}]);
	assert.equal(posted.a.state, 'success');
	assert.deepEqual(failures, []);
});

test('a PR that cannot be checked does not pass, and the others are still checked', async () => {
	const {posted, failures} = await run([{number: 1, sha: 'a', files: new Error('down')}, {number: 2, sha: 'b', files: CLEAN}]);
	assert.deepEqual([posted.a.state, posted.b.state], ['error', 'success']);
	assert.equal(failures.length, 1);
	assert.equal((await run([{number: 1, sha: 'a', files: CLEAN}], {}, {truncated: true})).posted.a.state, 'error');
});

test('PRs that share a commit pass only when all go into a main branch', async () => {
	const pair = (files, base) => [{number: 1, sha: 'a', files}, {number: 2, sha: 'a', files, base}];
	assert.equal((await run(pair(CLEAN, 'beta'))).posted.a.state, 'success');
	assert.equal((await run(pair(CLEAN, 'topic'))).posted.a.state, 'pending');
	assert.equal((await run(pair(DIRTY, 'topic'))).posted.a.state, 'failure');
});

test('only a status that changed is posted again', async () => {
	const prs = [{number: 1, sha: 'a', files: DIRTY}];
	const {posted} = await run(prs);
	assert.deepEqual((await run(prs, posted)).posted, {});
	assert.equal((await run(prs, {a: {state: 'success', description: 'No protected files changed.'}})).posted.a.state, 'failure');
});

test('a PR into another branch can fail but never gets a pass to carry over', async () => {
	const prs = files => [{number: 1, sha: 'a', base: 'topic', files}];
	assert.deepEqual((await run(prs(CLEAN))).posted, {});
	assert.equal((await run(prs(DIRTY))).posted.a.state, 'failure');
	for (const state of ['error', 'failure', 'success']) {
		assert.equal((await run(prs(CLEAN), {a: {state, description: 'old'}})).posted.a.state, 'pending');
	}
});

test('a PR that changes during the check gets no result', async () => {
	for (const latest of [{head: {sha: 'b'}}, {base: {ref: 'beta'}}]) {
		assert.deepEqual((await run([{number: 1, sha: 'a', files: CLEAN, latest}])).posted, {});
	}
});

test('failing to set a status fails the run', async () => {
	assert.equal((await run([{number: 1, sha: 'a', files: CLEAN}], {}, {postError: new Error('down')})).failures.length, 1);
});
