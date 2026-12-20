const {test} = require('node:test');
const assert = require('node:assert/strict');
const {execFileSync} = require('node:child_process');
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');
const {describe, merge} = require('../scripts/next-package-prs.cjs');
const {overview} = require('../scripts/maintain-next-promotion.cjs');

const repo = {full_name: 'example/ca'};
const last = 'a'.repeat(40);
const pr = (number, sha, extra = {}) => ({number, title: `Fix ${number}`, merged_at: `2026-12-1${number}T00:00:00Z`,
  merge_commit_sha: sha, user: {login: 'maintainer'}, head: {ref: `fix/${number}`}, base: {ref: 'next', repo}, ...extra});
function run(associated, installer = `<!-- next-merge: ${last} -->`) {
  const git = (command, range) => {
    if (command === 'show') { assert.equal(range, 'head:plugins/community.applications.plg'); return installer; }
    assert.equal(command, 'rev-list'); assert.equal(range, `${last}..head`);
    return Object.keys(associated).join('\n');
  };
  const github = {rest: {repos: {async listPullRequestsAssociatedWithCommit({commit_sha}) { return associated[commit_sha]; }}},
    async paginate(fn, args) { return fn(args); }};
  return describe({github, context: {repo: {owner: 'example', repo: 'ca'}}, baseSha: 'head', git});
}
const numbers = section => [...section.matchAll(/^- \[#(\d+)/gm)].map(match => Number(match[1]));

test('lists each PR merged since the last package once, oldest first', async () => {
  const section = await run({two: [pr(2, 'two')], one: [pr(1, 'one'), pr(2, 'two')]});
  assert.deepEqual(numbers(section), [1, 2]);
  assert.match(section, /\[#1 — Fix 1\]\(https:\/\/github\.com\/example\/ca\/pull\/1\)/);
  assert.match(section, new RegExp(`compare/${last}\\.\\.\\.head`));
});
test('includes stacked PRs and beta fixes but not package, promotion, open, or earlier PRs', async () => {
  const section = await run({one: [
    pr(1, 'one', {base: {ref: 'feat/parent', repo}}),
    pr(2, 'one', {user: {login: 'github-actions[bot]'}, head: {ref: 'automation/next-package'}}),
    pr(3, 'one', {head: {ref: 'next', repo}, base: {ref: 'beta', repo}}),
    pr(7, 'one', {head: {ref: 'beta', repo}, base: {ref: 'master', repo}}),
    pr(8, 'one', {base: {ref: 'beta', repo}, merged_at: '2026-12-18T00:00:00Z'}),
    pr(4, 'one', {merged_at: null}),
    pr(5, 'earlier'),
    pr(6, 'one', {base: {ref: 'next', repo: {full_name: 'fork/ca'}}}),
  ]});
  assert.deepEqual(numbers(section), [1, 8]);
});
test('PR titles cannot add markup, mentions, or markers', async () => {
  const section = await run({one: [pr(1, 'one', {title: '<!-- ca-next-package:end --> [x](http://bad) @team <b>hi</b>'})]});
  assert.equal(section.split('ca-next-package:end').length, 2);
  assert.doesNotMatch(section, /http:\/\/bad|@team|<b>/);
});
test('says so when there are no PRs, and refuses a missing marker', async () => {
  assert.match(await run({}), /No merged pull requests/);
  await assert.rejects(run({}, 'installer'), /last packaged merge/);
});
test('a later merge joins the list, and a merged package starts a new one', async t => {
  const root = fs.mkdtempSync(path.join(os.tmpdir(), 'ca-prs-'));
  t.after(() => fs.rmSync(root, {recursive: true, force: true}));
  const git = (...args) => execFileSync('git', ['-C', root, '-c', 'user.name=T', '-c', 'user.email=t@example.invalid', ...args],
    {encoding: 'utf8', stdio: ['ignore', 'pipe', 'ignore']}).trim();
  const commit = message => { git('add', '.'); git('commit', '--allow-empty', '-m', message); return git('rev-parse', 'HEAD'); };
  const installer = sha => fs.writeFileSync(path.join(root, 'plugins/community.applications.plg'), `<!-- next-merge: ${sha} -->`);
  const byCommit = {};
  const github = {rest: {repos: {async listPullRequestsAssociatedWithCommit({commit_sha}) { return byCommit[commit_sha] || []; }}},
    async paginate(fn, args) { return fn(args); }};
  const at = baseSha => describe({github, context: {repo: {owner: 'example', repo: 'ca'}}, baseSha, git});
  const mergePr = number => { const sha = commit(`PR ${number}`); byCommit[sha] = [pr(number, sha)]; return sha; };

  git('init', '-q'); fs.mkdirSync(path.join(root, 'plugins'));
  const start = commit('start'); installer(start); commit('package');
  let body = merge('Note.', await at(mergePr(1)));
  const second = mergePr(2);
  body = merge(body, await at(second));
  assert.deepEqual(numbers(body), [1, 2]);
  assert.ok(body.startsWith('Note.'));
  installer(second); commit('package');
  assert.deepEqual(numbers(await at(mergePr(3))), [3]);
});
test('the promotion overview still identifies each package', async () => {
  assert.equal(overview({body: await run({one: [pr(1, 'one')]})}), 'Update the next package to head.');
});
test('the workflow lists PRs up to the packaged head, before publishing, without blocking it', () => {
  const yaml = fs.readFileSync(path.join(__dirname, '../.github/workflows/next-promotion-pr.yml'), 'utf8');
  const step = yaml.split('      - name: List the pull requests in this package')[1].split('      - name: ')[0];
  assert.match(step, /continue-on-error: true/);
  assert.match(step, /CA_NEXT_BASE_SHA: \$\{\{ steps\.current\.outputs\.base_sha \}\}/);
  const paths = [...yaml.matchAll(/CA_NEXT_PRS_FILE: (.+)/g)].map(match => match[1]);
  assert.equal(paths.length, 2);
  assert.equal(paths[0], paths[1]);
  assert.ok(yaml.indexOf('List the pull requests in this package') < yaml.indexOf('run: bash scripts/open-next-package-pr.sh'));
});
