const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');
const maintain = require('../scripts/maintain-beta-release.cjs');

const installer = path.join(fs.mkdtempSync(path.join(os.tmpdir(), 'ca-beta-')), 'ca.plg');
fs.writeFileSync(installer, '<!ENTITY version   "2026.01.02">\n<CHANGES>\n###2026.01.02\n- Fixed: One @someone &amp;lt;b&amp;gt;\n- Added: Two\n\n###2026.01.01\n- Old\n</CHANGES>\n'.replace(/\n/g, '\r\n'));
test.after(() => fs.rmSync(path.dirname(installer), {recursive: true}));

function fixture({open = {}, ahead = 1} = {}) {
	const calls = [];
	const github = {
		async graphql(query, args) { calls.push({type: 'draft', ...args}); },
		rest: {
			repos: {async compareCommitsWithBasehead() { return {data: {ahead_by: ahead, files: ahead ? [{}] : []}}; }},
			pulls: {
				async list({base}) { return {data: open[base] ? [open[base]] : []}; },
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

test('keeps notes in an existing PR and returns it to draft while a package waits', async () => {
	const master = {number: 157, node_id: 'PR_157', body: 'My notes', draft: false};
	const f = fixture({open: {master}});
	await maintain({...f, packaged: true});
	const update = f.calls.find(call => call.type === 'update');
	assert.equal(update.pull_number, 157);
	assert.ok(update.body.startsWith('My notes\n\n'));
	assert.equal(f.calls.at(-1).id, 'PR_157');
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
