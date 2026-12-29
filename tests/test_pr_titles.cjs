const test = require('node:test');
const assert = require('node:assert/strict');
const {spawnSync} = require('node:child_process');
const {readFileSync} = require('node:fs');
const {join} = require('node:path');
const check = require('../scripts/check-pr-titles.cjs');

const GOOD = 'fix: show the right version';
const BAD = 'Update helpers.php';

// prs: [{number, sha, title, base}]. current maps a commit to the status it already has.
async function run(prs, current = {}, postError = () => {}) {
	const posted = {};
	const links = [];
	const failures = [];
	const github = {
		async paginate(method, args) {
			assert.equal(method, github.rest.pulls.list);
			assert.deepEqual(args, {owner: 'o', repo: 'r', state: 'open', per_page: 100});
			return (await method(args)).data;
		},
		rest: {
			pulls: {list: async () => ({data: prs.map(({number, sha, title, base = 'beta'}) => ({number, title, head: {sha}, base: {ref: base}}))})},
			repos: {
				getCombinedStatusForRef: async ({ref}) => ({data: {statuses: current[ref] ? [{context: 'pr-title', ...current[ref]}] : []}}),
				createCommitStatus: async ({owner, repo, sha, context, state, description, target_url}) => {
					postError(sha);
					assert.deepEqual([owner, repo, context], ['o', 'r', 'pr-title']);
					assert.ok(description.length <= 140);
					posted[sha] = {state, description};
					links.push(target_url);
				},
			},
		},
	};
	await check({github, context: {repo: {owner: 'o', repo: 'r'}, serverUrl: 'https://example.invalid', runId: 1},
		core: {info() {}, setFailed: message => failures.push(message)}});
	return {posted, failures, links};
}

test('titles that follow CONTRIBUTING.md pass', () => {
	for (const title of [GOOD, 'feat(apps): add a button', 'feat!: drop old versions', 'fix(apps)!: change the layout',
		"docs: explain CA's `next` branch (#12)", 'perf: load apps faster', 'revert: undo the memory limit',
		'feat: replace the spinner with Loading...', 'fix:  show the version']) {
		assert.equal(check.problem(title), undefined, title);
	}
});

test('the titles that automation writes pass', () => {
	for (const title of ['chore: release beta to master', 'build: release 2026.12.29a', 'chore(next): update package and installer']) {
		assert.equal(check.problem(title), undefined, title);
	}
});

test('a title without a known type fails', () => {
	for (const title of [BAD, 'Next', '', 'Fix: show the version', 'fix show the version', 'fix:show the version', 'fix : show the version',
		'fix(): show the version', 'feature: add a button', 'prefix: add a button', ' fix: show the version', 'fix: ', 'fix:  ',
		'Revert "fix: show the version"', "DON'T MERGE YET (rebuilding): chore(next): update package and installer"]) {
		assert.match(check.problem(title) || '', /^Start the title with a lowercase type/, title);
	}
});

test('a title that is cut off or says nothing fails', () => {
	for (const title of ['fix: delete source/communi…', 'fix: delete source/communi… (#12)', 'fix: delete source/communi… (beta) (#12)']) assert.match(check.problem(title) || '', /cut off/, title);
	for (const title of ['fix: bug', 'chore: updates ', 'fix: bug (#12)', 'fix: bug (beta)', 'fix: bug (beta) (#12)', 'fix: bug (#12) (beta)', 'fix: bug (o/r#1, #2)', 'fix: (#12) (#13)']) assert.match(check.problem(title) || '', /more than one word/, title);
});

test('a title made to slow the check down is judged at once', () => {
	const file = JSON.stringify(join(__dirname, '../scripts/check-pr-titles.cjs'));
	const title = JSON.stringify(`fix: a (${'#111/1'.repeat(41)}`);
	// In its own process, because a slow pattern cannot be stopped from the same one.
	const {error, status} = spawnSync(process.execPath, ['-e', `require(${file}).problem(${title})`], {timeout: 10000});
	assert.equal(error, undefined);
	assert.equal(status, 0);
});

test('CONTRIBUTING.md lists the same types', () => {
	const text = readFileSync(join(__dirname, '../CONTRIBUTING.md'), 'utf8');
	const section = text.split('Start the title with a type')[1].split('Describe what people will see')[0];
	const listed = [...section.matchAll(/`([a-z]+)(?:: [^`]*)?`/g)].map(match => match[1]);
	assert.deepEqual([...new Set(listed)].sort(), [...check.TYPES].sort());
});

test('PRs into any branch are checked', async () => {
	const bases = ['master', 'beta', 'next', 'topic', 'fix/other'];
	const all = title => bases.map((base, number) => ({number, sha: `s${number}`, title, base}));
	for (const [title, state] of [[GOOD, 'success'], [BAD, 'failure']]) {
		const {posted} = await run(all(title));
		assert.deepEqual(Object.values(posted).map(status => status.state), bases.map(() => state));
	}
});

test('PRs that share a commit pass only when every title is right', async () => {
	const pair = [{number: 1, sha: 'a', title: GOOD}, {number: 2, sha: 'a', title: BAD, base: 'topic'}];
	for (const prs of [pair, [...pair].reverse()]) {
		const {posted} = await run(prs);
		assert.equal(posted.a.state, 'failure');
		assert.match(posted.a.description, /^#2: Start .* revert$/);
	}
});

test('a description that is too long for GitHub is shortened', async () => {
	const {posted, failures} = await run([1234567, 1234568].map(number => ({number, sha: 'a', title: BAD})));
	assert.deepEqual(failures, []);
	assert.match(posted.a.description, /^#1234567: Start .*\.\.\.$/);
});

test('the status names a PR only when several share the commit, and links to the run', async () => {
	const {posted, links} = await run([{number: 1, sha: 'a', title: BAD}]);
	assert.equal(posted.a.description, check.problem(BAD));
	assert.deepEqual(links, ['https://example.invalid/o/r/actions/runs/1']);
});

test('correcting a title changes the status, and the same result is not posted again', async () => {
	const {posted} = await run([{number: 1, sha: 'a', title: BAD}]);
	assert.deepEqual((await run([{number: 1, sha: 'a', title: BAD}], posted)).posted, {});
	assert.equal((await run([{number: 1, sha: 'a', title: GOOD}], posted)).posted.a.state, 'success');
});

test('failing to set a status fails the run, and the other PRs are still checked', async () => {
	const prs = [{number: 1, sha: 'a', title: GOOD}, {number: 2, sha: 'b', title: GOOD}];
	const {posted, failures} = await run(prs, {}, sha => { if (sha === 'a') throw new Error('down'); });
	assert.equal(failures.length, 1);
	assert.equal(posted.b.state, 'success');
});

test('the workflow runs for every branch, for edited titles and after the actions that open PRs', () => {
	const read = file => readFileSync(join(__dirname, '../.github/workflows', file), 'utf8');
	const workflow = read('pr-title.yml');
	const event = workflow.match(/^  pull_request_target:\n((?:    .*\n)+)/m)[1];
	assert.equal(event, '    types: [opened, synchronize, reopened, edited, closed]\n');
	// The first one is only in the next branch, so its name cannot be read here.
	const names = ['Maintain next to beta promotion PR', read('release.yml').match(/^name: (.+)$/m)[1]];
	assert.ok(workflow.includes(`    workflows: [${names.join(', ')}]\n    types: [completed]\n`));
	assert.match(workflow, /^permissions:\n  contents: read\n  pull-requests: read\n  statuses: write\n\n/m);
	assert.match(workflow, /ref: \$\{\{ github\.event\.repository\.default_branch \}\}/);
});
