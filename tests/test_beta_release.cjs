const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');
const maintain = require('../scripts/maintain-beta-release.cjs');

const installer = path.join(fs.mkdtempSync(path.join(os.tmpdir(), 'ca-beta-')), 'ca.plg');
fs.writeFileSync(installer, '<!ENTITY version   "2026.01.02">\n<CHANGES>\n###2026.01.02\n- Fixed: One @someone &amp;lt;b&amp;gt;\n- Added: Two\n\n###2026.01.01\n- Old\n</CHANGES>\n'.replace(/\n/g, '\r\n'));
test.after(() => fs.rmSync(path.dirname(installer), {recursive: true}));

function fixture({open = {}, ahead = 1, behind = 0, commits = [], closed = []} = {}) {
	const calls = [];
	const github = {
		async paginate(fn, args) { return (await fn(args)).data; },
		async graphql(query, args) { calls.push({type: 'draft', ...args}); },
		rest: {
			repos: {
				async compareCommitsWithBasehead({page}) {
					return {data: {ahead_by: ahead, behind_by: behind, files: ahead ? [{}] : [],
						commits: commits.slice((page - 1) * 100, page * 100).map(sha => ({sha, parents: sha === 'squash' ? [1] : [1, 2]}))}};
				},
			},
			pulls: {
				async list({base, state}) { return state === 'closed' ? {data: closed} : {data: open[base] ? [open[base]] : []}; },
				async create(args) { calls.push({type: 'create', ...args}); return {data: {number: 50}}; },
				async update(args) { calls.push({type: 'update', ...args}); },
			},
		},
	};
	return {calls, github, context: {repo: {owner: 'example', repo: 'ca'}}, core: {info() {}}, installer};
}

test('opens the package PR and a draft PR to master that waits for it', async () => {
	const f = fixture();
	await maintain({...f, packaged: true});
	const [pkg, promotion] = f.calls;
	assert.deepEqual([pkg.head, pkg.base, pkg.draft], ['automation/beta-package', 'beta', false]);
	assert.deepEqual([promotion.head, promotion.base, promotion.draft], ['beta', 'master', true]);
	assert.match(promotion.body, /Merge package PR #50 into beta first/);
	assert.match(promotion.body, /### 2026\.01\.02\n- Fixed: One &#64;someone &lt;b&gt;\n- Added: Two\n/);
	assert.doesNotMatch(promotion.body, /Old/);
});

test('keeps notes in an existing PR and drafts it before packaging', async () => {
	const master = {number: 157, node_id: 'PR_157', body: 'My notes', draft: false};
	const f = fixture({open: {master}});
	await maintain.draft(f);
	assert.deepEqual(f.calls, [{type: 'draft', id: 'PR_157'}]);
	await maintain({...f, packaged: true});
	const update = f.calls.find(call => call.type === 'update');
	assert.equal(update.pull_number, 157);
	assert.ok(update.body.startsWith('My notes\n\n'));
});

test('reports an included package, leaves the draft state alone and is repeatable', async () => {
	const master = {number: 157, node_id: 'PR_157', body: 'My notes', draft: false};
	const f = fixture({open: {master}});
	await maintain({...f, packaged: false});
	assert.deepEqual(f.calls.map(call => call.type), ['update']);
	assert.match(f.calls[0].body, /Package 2026\.01\.02 is included/);
	master.body = f.calls.pop().body;
	await maintain({...f, packaged: false});
	assert.equal(f.calls.length, 0);
});

test('does nothing when beta matches master, and refuses broken markers', async () => {
	const f = fixture({ahead: 0});
	await maintain({...f, packaged: false});
	assert.equal(f.calls.length, 0);
	assert.throws(() => maintain.replaceSection('<!-- ca-beta-release:start -->', 'x'), /malformed/);
});

test('says when beta must first take commits from master', async () => {
	const f = fixture({behind: 1});
	await maintain({...f, packaged: false});
	assert.match(f.calls[0].body, /Master has 1 commit\(s\) that beta does not/);
});

test('refuses an installer whose change log is for another version', () => {
	const text = fs.readFileSync(installer, 'utf8').replace('"2026.01.02"', '"2026.01.03"');
	assert.throws(() => maintain.release(text), /newest change log entry is 2026\.01\.02/);
});

test('lists every pull request merged since master, across pages', async () => {
	const repo = {full_name: 'example/ca'};
	const pr = (number, sha, ref = `fix/${number}`, extra = {}) => ({number, title: `fix: <b> ${number} @x`, merged_at: `2026-01-01T00:00:${number}Z`,
		merge_commit_sha: sha, head: {ref, repo}, base: {ref: 'beta', repo}, ...extra});
	const commits = Array.from({length: 101}, (_, index) => `c${index}`);
	const f = fixture({commits: [...commits, 'squash'], closed: [
		pr(12, 'c0'), pr(13, 'elsewhere'), pr(11, 'c1'), pr(14, 'c1', 'automation/beta-package'), pr(15, 'c1', 'next'),
		pr(16, 'c2', 'fix/16', {merged_at: null}), pr(17, 'c100', 'beta', {head: {ref: 'beta', repo: {full_name: 'fork/ca'}}}),
		pr(18, 'squash', 'next'),
	]});
	await maintain({...f, packaged: false});
	assert.match(f.calls[0].body, /since master \(4\)\n\n- #11: fix: &lt;b> 11 &#64;x\n- #12: .*\n- #17: .*\n- #18: .*\n<!--/);
});
