const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');
const {execFileSync} = require('node:child_process');
const {releasePr, packagePr, replaceSection} = require('../scripts/maintain-release-prs.cjs');

const installer = path.join(fs.mkdtempSync(path.join(os.tmpdir(), 'ca-release-')), 'ca.plg');
fs.writeFileSync(installer, '<!ENTITY version   "2026.01.02">\n<CHANGES>\n###2026.01.02\n- Fixed: One @someone &amp;lt;b&amp;gt;\n- Added: Two\n\n###2026.01.01\n- Old\n</CHANGES>\n'.replace(/\n/g, '\r\n'));
test.after(() => fs.rmSync(path.dirname(installer), {recursive: true}));

function fixture({open = {}, commits = [], closed = []} = {}) {
	const calls = [];
	const github = {
		async paginate(fn, args) { return (await fn(args)).data; },
		rest: {
			repos: {async compareCommitsWithBasehead({page, basehead}) {
				assert.equal(basehead, 'master...beta');
				return {data: {commits: commits.slice((page - 1) * 100, page * 100).map(sha => ({sha, parents: sha === 'squash' ? [1] : [1, 2]}))}};
			}},
			pulls: {
				async list({base, head, state}) {
					if (state === 'closed') return {data: closed};
					assert.equal(base, 'master');
					return {data: open[head] ? [open[head]] : []};
				},
				async create(args) { calls.push({type: 'create', ...args}); return {data: {number: 50}}; },
				async update(args) { calls.push({type: 'update', ...args}); },
			},
		},
	};
	return {calls, github, context: {repo: {owner: 'example', repo: 'ca'}}, core: {info() {}}};
}

test('opens the release PR with every pull request merged since master, across pages', async () => {
	const repo = {full_name: 'example/ca'};
	const pr = (number, sha, ref = `fix/${number}`, extra = {}) => ({number, title: `fix: <b> ${number} @x`, merged_at: `2026-01-01T00:00:${number}Z`,
		merge_commit_sha: sha, head: {ref, repo}, base: {ref: 'beta', repo}, ...extra});
	const commits = Array.from({length: 101}, (_, index) => `c${index}`);
	const f = fixture({commits: [...commits, 'squash'], closed: [
		pr(12, 'c0'), pr(13, 'elsewhere'), pr(11, 'c1'), pr(14, 'c1', 'automation/next-package'), pr(15, 'c1', 'next'),
		pr(16, 'c2', 'fix/16', {merged_at: null}), pr(17, 'c100', 'beta', {head: {ref: 'beta', repo: {full_name: 'fork/ca'}}}),
		pr(18, 'squash', 'next'),
	]});
	await releasePr(f);
	assert.deepEqual([f.calls[0].head, f.calls[0].base, f.calls[0].draft], ['automation/release', 'master', true]);
	assert.match(f.calls[0].body, /since master \(4\)\n\n- #11: fix: &lt;b> 11 &#64;x\n- #12: .*\n- #17: .*\n- #18: .*\n<!--/);
});

test('refreshes only its own section of an open PR', async () => {
	const f = fixture({open: {'example:automation/release': {number: 60, body: 'My notes', draft: true}}});
	await releasePr(f);
	assert.equal(f.calls.length, 1);
	assert.equal(f.calls[0].type, 'update');
	assert.equal(f.calls[0].pull_number, 60);
	assert.ok(f.calls[0].body.startsWith('My notes\n\n<!-- ca-release:start -->'));
	assert.throws(() => replaceSection('<!-- ca-release:start -->', 'x'), /malformed/);
});

test('returns a ready PR to draft before new content is pushed', () => {
	const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'ca-draft-'));
	try {
		const git = (...args) => execFileSync('git', ['-C', dir, '-c', 'user.name=t', '-c', 'user.email=t@example.invalid', ...args]);
		const commit = text => {
			fs.writeFileSync(path.join(dir, 'file'), text);
			git('add', 'file');
			git('commit', '-q', '--allow-empty', '-m', text);
		};
		git('init', '-q');
		commit('old');
		git('update-ref', 'refs/remotes/origin/automation/release', 'HEAD');
		// Answers "gh pr list" from $PRS through the script's own filter, and logs everything else.
		fs.writeFileSync(path.join(dir, 'gh'), '#!/bin/bash\nif [[ "$2" == list ]]; then\n\t[[ -n "$PRS" ]] || exit 1\n\tjq -r "${@: -1}" <<< "$PRS"\nelse\n\techo "$*" >> "$LOG"\nfi\n', {mode: 0o755});
		const log = path.join(dir, 'log');
		const run = (prs, branch = 'automation/release') => {
			fs.writeFileSync(log, '');
			execFileSync('bash', [path.resolve(__dirname, '../scripts/redraft-release-pr.sh'), branch], {cwd: dir, stdio: 'pipe',
				env: {...process.env, PATH: `${dir}:${process.env.PATH}`, GITHUB_REPOSITORY: 'o/r', LOG: log, PRS: prs && JSON.stringify(prs)}});
			return fs.readFileSync(log, 'utf8');
		};
		const pr = (number, isDraft = false, isCrossRepository = false) => ({number, isDraft, isCrossRepository});
		commit('old');
		assert.equal(run([pr(1)]), '', 'the same content keeps the PR ready');
		commit('new');
		assert.equal(run([pr(1), pr(2, true), pr(3, false, true)]), 'pr ready 1 --repo o/r --undo\n');
		assert.equal(run([]), '');
		assert.equal(run([], 'automation/package'), '', 'a branch that does not exist yet');
		assert.throws(() => run(''), 'a failed lookup must stop the push');
	} finally {
		fs.rmSync(dir, {recursive: true});
	}
});

test('opens the package PR with its version and change log', async () => {
	const f = fixture();
	await packagePr({...f, installer});
	assert.deepEqual([f.calls[0].head, f.calls[0].title, f.calls[0].draft], ['automation/package', 'build: release 2026.01.02', true]);
	assert.match(f.calls[0].body, /## 2026\.01\.02\n\n- Fixed: One &#64;someone &lt;b&gt;\n- Added: Two\n/);
	assert.doesNotMatch(f.calls[0].body, /Old/);
});

test('accepts spaces after the change log tag', async () => {
	const spaced = `${installer}.spaced`;
	fs.writeFileSync(spaced, fs.readFileSync(installer, 'utf8').replace('<CHANGES>', '<CHANGES> '));
	const f = fixture();
	await packagePr({...f, installer: spaced});
	assert.match(f.calls[0].body, /- Fixed: One/);
});

test('refuses an installer whose change log is for another version', async () => {
	const other = `${installer}.other`;
	fs.writeFileSync(other, fs.readFileSync(installer, 'utf8').replace('"2026.01.02"', '"2026.01.03"'));
	await assert.rejects(packagePr({...fixture(), installer: other}), /differ/);
});
