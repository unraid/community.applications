const {test, assert} = require('./chatty.cjs');
const {hold, settle} = require('../scripts/hold-next-package-pr.cjs');

const TITLE = 'chore(next): update package and installer';
const PREFIX = "DON'T MERGE YET (rebuilding): ";
const repository = {full_name: 'example/ca'};
const packagePr = (extra = {}) => ({number: 328, node_id: 'PR_328', title: TITLE, draft: false, user: {login: 'github-actions[bot]'},
	head: {ref: 'automation/next-package', repo: repository}, ...extra});

// Behaves like GitHub: every change is kept, and listed in the order it was made.
function fixture(pr, {next = 'built', deny = '', during = {}} = {}) {
	const changes = [];
	const change = (name, apply) => {
		if (name === deny) throw new Error(`GitHub refused: ${name}`);
		changes.push(name);
		apply();
		during[name]?.(f);
	};
	const github = {
		rest: {
			repos: {async getBranch({branch}) {
				assert.equal(branch, 'next', 'only next is compared with the package');
				return {data: {commit: {sha: f.next}}};
			}},
			pulls: {
				async list({base, head, state}) {
					assert.deepEqual({base, head, state}, {base: 'next', head: 'example:automation/next-package', state: 'open'},
						'only the open package pull request into next is looked up');
					return pr ? [{...pr}] : [];
				},
				async update({pull_number, title}) {
					assert.equal(pull_number, pr.number, 'only the package pull request is changed');
					change('title', () => { pr.title = title; });
				},
			},
		},
		async graphql(query, {id}) {
			assert.equal(id, pr.node_id, 'only the draft state of the package pull request is changed');
			const draft = query.includes('convertPullRequestToDraft');
			change(draft ? 'draft' : 'ready', () => { pr.draft = draft; });
			return {[draft ? 'convertPullRequestToDraft' : 'markPullRequestReadyForReview']: {pullRequest: {isDraft: pr.draft}}};
		},
		async paginate(list, args) { return list(args); },
	};
	const f = {github, context: {repo: {owner: 'example', repo: 'ca'}}, core: {info() {}}, builtSha: 'built', changes, next};
	return f;
}

test('a source merge puts the package PR on hold, and the finished rebuild releases it', async () => {
	const pr = packagePr();
	const f = fixture(pr);
	await hold(f);
	assert.equal(pr.title, `DON'T MERGE YET (rebuilding): ${TITLE}`, 'the title warns against merging');
	assert.equal(pr.draft, true, 'the pull request is a draft, so it cannot be merged');
	await hold(f);
	assert.deepEqual(f.changes, ['title', 'draft'], 'holding it again changes nothing');
	await settle(f);
	assert.equal(pr.title, TITLE, 'the title is back to what it was');
	assert.equal(pr.draft, false, 'the pull request is ready again');
	await settle(f);
	assert.deepEqual(f.changes, ['title', 'draft', 'ready', 'title'], 'releasing it again changes nothing');
});

test('a merge during the rebuild keeps the hold', async () => {
	const pr = packagePr({title: PREFIX + TITLE, draft: true});
	const f = fixture(pr, {next: 'newer'});
	await settle(f);
	assert.deepEqual(f.changes, [], 'the older run does not release the pull request');
});

test('a merge during the rebuild also holds a package PR that was just opened', async () => {
	const pr = packagePr();
	await settle(fixture(pr, {next: 'newer'}));
	assert.ok(pr.title.startsWith(PREFIX), 'the title of the new pull request warns against merging');
	assert.equal(pr.draft, true, 'the new pull request is a draft');
});

test('a title someone changed is kept', async () => {
	const pr = packagePr({title: 'chore(next): my title'});
	const f = fixture(pr);
	await hold(f);
	await settle(f);
	assert.equal(pr.title, 'chore(next): my title', 'the changed title comes back');
});

test('a failed rebuild says so in the title, and the next rebuild clears it', async () => {
	const pr = packagePr();
	const f = fixture(pr);
	await hold(f);
	await hold({...f, why: 'rebuild failed, re-run the action'});
	assert.equal(pr.title, `DON'T MERGE YET (rebuild failed, re-run the action): ${TITLE}`, 'the title says what to do');
	assert.equal(pr.draft, true, 'the pull request is still a draft');
	await hold(f);
	assert.equal(pr.title, PREFIX + TITLE, 'the next run says that it is rebuilding');
	await settle(f);
	assert.equal(pr.title, TITLE, 'the title is back to what it was');
	assert.equal(pr.draft, false, 'the pull request is ready again');
});

test('a draft without the warning gets it during a rebuild, and is ready after it', async () => {
	const pr = packagePr({draft: true});
	const f = fixture(pr);
	await hold(f);
	assert.equal(pr.title, PREFIX + TITLE, 'the title warns against merging');
	await settle(f);
	assert.deepEqual([pr.title, pr.draft], [TITLE, false], 'the pull request is ready with its own title');
});

test('a hold and a release at the same moment are put right by the run that follows', async () => {
	// One run is stopped before one of its changes, the other runs completely, and then the first goes on.
	for (const [first, second, start] of [[hold, settle, packagePr()], [settle, hold, packagePr({title: PREFIX + TITLE, draft: true})]]) {
		for (const stop of [1, 2]) {
			const pr = {...start};
			const f = fixture(pr);
			let calls = 0;
			const pause = real => async (...args) => {
				if (++calls === stop) await second(f);
				return real(...args);
			};
			const {pulls} = f.github.rest;
			await first({...f, github: {...f.github, graphql: pause(f.github.graphql),
				rest: {...f.github.rest, pulls: {...pulls, update: pause(pulls.update)}}}});
			await settle(f);
			assert.deepEqual([pr.title, pr.draft], [TITLE, false], `${second.name} before change ${stop} of ${first.name}: ready with its own title in the end`);
		}
	}
});

test('an older run keeps the reason that a newer run gave', async () => {
	const pr = packagePr();
	const f = fixture(pr, {next: 'newer'});
	await hold({...f, why: 'not rebuilt, re-run the action'});
	await settle(f);
	assert.equal(pr.title, `DON'T MERGE YET (not rebuilt, re-run the action): ${TITLE}`, 'the title does not promise a rebuild');
	assert.equal(pr.draft, true, 'the pull request is still a draft');
});

test('a merge while the PR is released puts it back on hold', async () => {
	for (const step of ['ready', 'title']) {
		const pr = packagePr({title: PREFIX + TITLE, draft: true});
		await settle(fixture(pr, {during: {[step]: f => { f.next = 'newer'; }}}));
		assert.deepEqual([pr.title, pr.draft], [PREFIX + TITLE, true], `a merge during the "${step}" change: the pull request is on hold`);
	}
});

test('a title edited while the PR is released is kept', async () => {
	const pr = packagePr({title: PREFIX + TITLE, draft: true});
	await settle(fixture(pr, {during: {ready() { pr.title = `${PREFIX}chore(next): edited`; }}}));
	assert.equal(pr.title, 'chore(next): edited', 'the edit is there, without the warning');
});

test('a refused title still makes the PR a draft', async () => {
	const pr = packagePr();
	await assert.rejects(hold(fixture(pr, {deny: 'title'})), /refused: title/, 'the refused title change is reported');
	assert.equal(pr.draft, true, 'the pull request cannot be merged');
});

test('a refused change leaves the PR on hold, and the next try finishes the work', async () => {
	const pr = packagePr();
	await assert.rejects(hold(fixture(pr, {deny: 'draft'})), /refused: draft/, 'a refused draft change is reported');
	assert.ok(pr.title.startsWith(PREFIX), 'the title already warns against merging');
	await hold(fixture(pr));
	assert.equal(pr.draft, true, 'the next try makes it a draft');
	await assert.rejects(settle(fixture(pr, {deny: 'ready'})), /refused: ready/, 'a refused ready change is reported');
	assert.ok(pr.title.startsWith(PREFIX), 'the title still warns against merging');
	await assert.rejects(settle(fixture(pr, {deny: 'title'})), /refused: title/, 'a refused title change is reported');
	await settle(fixture(pr));
	assert.equal(pr.title, TITLE, 'the next try restores the title');
	assert.equal(pr.draft, false, 'and leaves the pull request ready');
});

test('other pull requests are never touched', async () => {
	for (const [about, pr] of [
		['no package pull request', null],
		['the same branch in a fork', packagePr({head: {ref: 'automation/next-package', repo: {full_name: 'fork/ca'}}})],
		['a pull request opened by a person', packagePr({user: {login: 'maintainer'}})],
	]) {
		const f = fixture(pr);
		await hold(f);
		await settle(f);
		assert.deepEqual(f.changes, [], `${about}: nothing is changed`);
	}
});
