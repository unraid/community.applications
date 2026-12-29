const test = require('node:test');
const assert = require('node:assert/strict');
const check = require('../scripts/check-protected-files.cjs');

const BEFORE = {'.github/a': '1', 'scripts/a.sh': '1', 'source/a.php': '1', 'docs/a': '1',
	'tests/test_old.php': '1', 'tests/fixtures/old.json': '1', 'tests/lib.php': '1'};

// prs: [{number, sha, files, base, latest, user, ref, repo}]. files maps each changed path to its new content,
// to null when deleted, or to {mode} for a link; or it is an Error. before and target are what the merge base and the target branch have on top of BEFORE.
async function run(prs, current = {}, {postError, truncated, before = {}, target = {}} = {}) {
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
				list: async () => ({data: prs.map(({number, sha, base = 'next', user = 'person', ref = 'topic', repo = 'o/r'}) => ({number, user: {login: user},
					head: {sha, ref, repo: repo && {full_name: repo}}, base: {ref: base, repo: {full_name: 'o/r'}}}))}),
				async get({pull_number}) {
					const {sha, base = 'next', latest} = prs.find(pr => pr.number === pull_number);
					return {data: {head: {sha}, base: {ref: base}, ...latest}};
				},
			},
			git: {
				async getTree({tree_sha, recursive}) {
					assert.equal(recursive, '1');
					if (tree_sha === 'before') return {data: {tree: tree({...BEFORE, ...before})}};
					if (tree_sha === 'target') return {data: {tree: tree({...BEFORE, ...target})}};
					const {files} = prs.find(pr => pr.sha === tree_sha);
					if (files instanceof Error) throw files;
					return {data: {truncated, tree: tree({...BEFORE, ...before, ...files})}};
				},
			},
			repos: {
				async compareCommitsWithBasehead({basehead}) {
					assert.ok(prs.some(({sha, base = 'next'}) => basehead === `${base}...${sha}`), basehead);
					return {data: {merge_base_commit: {sha: 'before'}, base_commit: {sha: 'target'}}};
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
		{'renovate.json': '1'}, {'.coderabbit.yaml': '1'}, {'subprocess.py': '1'}, {'re/__init__.py': '1'}, {'json.so': '1'}, {'tests/test_old.php': '2'}, {'tests/fixtures/old.json': '2'}, {'tests/lib.php': '2'},
		{'.github/a': {mode: '120000'}}, {scripts: {mode: '120000'}}, {tests: {mode: '120000'}}];
	const {posted} = await run(cases.map((files, i) => ({number: i, sha: `s${i}`, files: {...CLEAN, ...files}})));
	for (const i of cases.keys()) assert.equal(posted[`s${i}`].state, 'failure', JSON.stringify(cases[i]));
	assert.match(posted.s0.description, /changes \.github\/a$/);
});

test('new tests and fixtures pass on every main branch', async () => {
	const files = {...CLEAN, 'tests/test_a.php': '1', 'tests/test_a.js': '1', 'tests/test_a.cjs': '1', 'tests/test_a.py': '1',
		'tests/helper.php': '1', 'tests/helper.cjs': '1', 'tests/fixtures/new/a.json': '1'};
	for (const base of ['master', 'beta', 'next']) {
		assert.deepEqual((await run([{number: 1, sha: 'a', base, files}])).posted.a, {state: 'success', description: 'No protected files changed.'});
	}
});

test('deleting, moving or changing an existing test fails, also next to a new test', async () => {
	const added = {'tests/test_a.php': '1'};
	const cases = [{'tests/test_old.php': null}, {'tests/test_old.php': null, 'tests/test_moved.php': '1'}, {'tests/test_old.php': '2'},
		{'tests/test_old.php': {mode: '100755'}}, {'tests/test_old.php': {mode: '120000'}}, {'tests/fixtures/old.json': null}];
	const {posted} = await run(cases.map((files, i) => ({number: i, sha: `s${i}`, files: {...added, ...files}})));
	for (const [i, files] of cases.entries()) {
		assert.deepEqual(posted[`s${i}`], {state: 'failure', description: `Needs an admin: changes ${Object.keys(files)[0]}`});
	}
});

test('a test that only the target branch has is not new when the PR changes it', async () => {
	const prs = [{number: 1, sha: 'a', files: {'tests/test_a.php': '2'}}];
	assert.equal((await run(prs, {}, {target: {'tests/test_a.php': '1'}})).posted.a.description, 'Needs an admin: changes tests/test_a.php');
	assert.equal((await run(prs, {}, {target: {'tests/test_a.php': '2'}})).posted.a.state, 'success');
});

test('a new file that is not a plain test, helper or fixture still needs an admin', async () => {
	const cases = [{'tests/hashlib.py': '1'}, {'tests/helper.js': '1'}, {'tests/package.json': '1'}, {'tests/fixtures.py': '1'}, {'tests/container/Dockerfile': '1'},
		{'tests/test_old.so': '1'}, {'tests/test_old.pyc': '1'}, {'tests/test_a.phpx': '1'}, {'tests/test_a.sh': '1'}, {'tests/test_old/__init__.py': '1'},
		{'scripts/tests/test_a.php': '1'}, {'scripts/tests/fixtures/a.sh': '1'}, {'.github/tests/test_a.php': '1'},
		{'tests/test_a.php': {mode: '120000'}}, {'tests/fixtures/a': {mode: '120000'}}, {'tests/fixtures/a': {mode: '160000'}}];
	const {posted} = await run(cases.map((files, i) => ({number: i, sha: `s${i}`, files})));
	for (const i of cases.keys()) assert.equal(posted[`s${i}`].state, 'failure', JSON.stringify(cases[i]));
});

test('a new fixture that is a release file still fails', async () => {
	const pr = base => [{number: 1, sha: 'a', base, files: {'tests/fixtures/a.plg': '1'}}];
	assert.equal((await run(pr('beta'))).posted.a.description, 'Only the release action may change .plg');
	assert.equal((await run(pr('next'))).posted.a.description, 'Only the package action may change .plg');
	assert.equal((await run(pr('master'))).posted.a.state, 'success');
});

test('a link in the top folder fails, because it can stand in for a protected file', async () => {
	for (const mode of ['120000', '160000']) {
		const {posted} = await run([{number: 1, sha: 'a', files: {subprocess: {mode}, 'source/evil/__init__.py': '1'}}]);
		assert.equal(posted.a.state, 'failure');
	}
});

test('other files pass, also when their names look alike', async () => {
	const files = {...CLEAN, 'source/scripts/a.js': '1', 'docs/.github/a': '1', 'docs/renovate.json': '1', 'scripts.md': '1',
		'source/tests/a.php': '1', 'docs/test_a.py': '1', 'source/a/__init__.py': '1', 'source/link': {mode: '120000'}, 'docs/a': null};
	const {posted, failures} = await run([{number: 1, sha: 'a', files}]);
	assert.equal(posted.a.state, 'success');
	assert.deepEqual(failures, []);
});

const CHECKSUMS = 'source/community.applications/usr/local/emhttp/plugins/community.applications/ca.md5';
const INSTALLER = 'plugins/community.applications.plg';
const PACKAGE = 'archive/community.applications-2026.12.24-x86_64-1.txz';
const RELEASE = {[CHECKSUMS]: '2', [INSTALLER]: '2', [PACKAGE]: '1'};
const ACTION = {user: 'github-actions[bot]', ref: 'automation/package'};

test('a PR into beta fails when it changes a release file', async () => {
	const cases = [{[CHECKSUMS]: '2'}, {[INSTALLER]: '2'}, {[PACKAGE]: '1'}, {'plugins/other.PLG': '1'}, {[INSTALLER]: {mode: '120000'}}];
	const {posted} = await run(cases.map((files, i) => ({number: i, sha: `s${i}`, base: 'beta', files: {...CLEAN, ...files}})));
	for (const i of cases.keys()) assert.equal(posted[`s${i}`].state, 'failure', JSON.stringify(cases[i]));
	assert.equal(posted.s0.description, 'Only the release action may change ca.md5');
	const {posted: similar} = await run([{number: 1, sha: 'a', base: 'beta', files: {'docs/ca.md5.txt': '1', 'docs/not-ca.md5': '1', 'docs/plg': '1'}}]);
	assert.equal(similar.a.state, 'success');
});

test('release files pass in a PR into beta only when the release action opened it', async () => {
	const pr = extra => [{number: 1, sha: 'a', base: 'beta', files: RELEASE, ...ACTION, ...extra}];
	for (const ref of ['automation/package', 'automation/release']) assert.equal((await run(pr({ref}))).posted.a.state, 'success');
	for (const extra of [{user: 'person'}, {ref: 'topic'}, {ref: 'next'}, {repo: 'fork/r'}, {repo: null}]) {
		assert.equal((await run(pr(extra))).posted.a.state, 'failure', JSON.stringify(extra));
	}
});

test('the release action still needs an admin for protected files', async () => {
	const {posted} = await run([{number: 1, sha: 'a', base: 'beta', files: {...RELEASE, ...DIRTY}, ...ACTION}]);
	assert.deepEqual(posted.a, {state: 'failure', description: 'Needs an admin: changes .github/a'});
});

test('release files in PRs into master are left to the checks of that branch', async () => {
	assert.equal((await run([{number: 1, sha: 'a', base: 'master', files: RELEASE}])).posted.a.state, 'success');
});

test('only the package action may change an installer in a PR into next', async () => {
	const pr = extra => [{number: 1, sha: 'a', base: 'next', files: RELEASE, user: ACTION.user, ref: 'automation/next-package', ...extra}];
	assert.equal((await run(pr())).posted.a.state, 'success');
	for (const extra of [{user: 'person'}, {ref: 'topic'}, {ref: 'automation/package'}, {ref: 'automation/release'}, {ref: 'automation/next-package-2'},
		{user: 'renovate[bot]'}, {repo: 'fork/r'}, {repo: null}]) {
		assert.deepEqual((await run(pr(extra))).posted.a, {state: 'failure', description: 'Only the package action may change .plg'}, JSON.stringify(extra));
	}
	for (const files of [{'plugins/other.PLG': '1'}, {'source/a.plg': '1'}, {[INSTALLER]: '2'}, {[INSTALLER]: null}, {[INSTALLER]: {mode: '120000'}}]) {
		assert.equal((await run([{number: 1, sha: 'a', files}], {}, {before: {[INSTALLER]: '1'}})).posted.a.state, 'failure', JSON.stringify(files));
	}
	const similar = {'docs/a.plg.md': '1', 'docs/plg': '1'};
	assert.equal((await run([{number: 1, sha: 'a', files: similar}], {}, {before: {[INSTALLER]: '1'}})).posted.a.state, 'success');
	// The action of next has no such right on beta.
	assert.equal((await run(pr({base: 'beta'}))).posted.a.state, 'failure');
});

test('the package action still needs an admin for protected files', async () => {
	const {posted} = await run([{number: 1, sha: 'a', files: {...RELEASE, ...DIRTY}, user: ACTION.user, ref: 'automation/next-package'}]);
	assert.deepEqual(posted.a, {state: 'failure', description: 'Needs an admin: changes .github/a'});
});

test('a commit in PRs into several branches has to follow the rules of each', async () => {
	const pair = (...bases) => bases.map((base, i) => ({number: i, sha: 'a', base, files: {[INSTALLER]: '2'}}));
	for (const bases of [['master', 'next'], ['next', 'master']]) {
		assert.equal((await run(pair(...bases))).posted.a.description, 'Only the package action may change .plg');
	}
	for (const bases of [['beta', 'next'], ['next', 'beta']]) {
		assert.equal((await run(pair(...bases))).posted.a.description, 'Only the package or release action may change .plg');
	}
});

test('checksums and packages in a PR into next are left to the checks of that branch', async () => {
	assert.equal((await run([{number: 1, sha: 'a', files: {[CHECKSUMS]: '2', [PACKAGE]: '1'}}])).posted.a.state, 'success');
});

test('a PR with release files fails once it is pointed at beta', async () => {
	const {posted} = await run([{number: 1, sha: 'a', base: 'master', files: RELEASE}]);
	assert.equal((await run([{number: 1, sha: 'a', base: 'beta', files: RELEASE}], posted)).posted.a.state, 'failure');
});

test('a PR that breaks both rules names both, however many release files it has', async () => {
	const packages = Object.fromEntries([...'abcdefgh'].map(letter => [PACKAGE.replace('-x86', `${letter}-x86`), '1']));
	const {posted} = await run([{number: 1, sha: 'a', base: 'beta', files: {...RELEASE, ...packages, ...DIRTY}}]);
	assert.equal(posted.a.description, 'Only the release action may change ca.md5, .txz, .plg. Needs an admin: changes .github/a');
});

test('a link in the top folder that is named like a release file still needs an admin', async () => {
	for (const base of ['master', 'beta', 'next']) {
		const {posted} = await run([{number: 1, sha: 'a', base, files: {'x.plg': {mode: '120000'}}, ...ACTION}]);
		assert.deepEqual(posted.a, {state: 'failure', description: 'Needs an admin: changes x.plg'});
	}
});

test('a person cannot pass release files by sharing a commit with another PR', async () => {
	const person = {number: 1, sha: 'a', base: 'beta', files: RELEASE};
	for (const other of [{...person, number: 2, ...ACTION}, {...person, number: 2, base: 'next'}]) {
		for (const prs of [[person, other], [other, person]]) assert.equal((await run(prs)).posted.a.state, 'failure');
	}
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
