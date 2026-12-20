const {test} = require('node:test');
const assert = require('node:assert/strict');
const {describe} = require('../scripts/next-package-prs.cjs');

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
test('includes stacked PRs but not package, promotion, open, or earlier PRs', async () => {
  const section = await run({one: [
    pr(1, 'one', {base: {ref: 'feat/parent', repo}}),
    pr(2, 'one', {user: {login: 'github-actions[bot]'}, head: {ref: 'automation/next-package'}}),
    pr(3, 'one', {base: {ref: 'beta', repo}}),
    pr(4, 'one', {merged_at: null}),
    pr(5, 'earlier'),
    pr(6, 'one', {base: {ref: 'next', repo: {full_name: 'fork/ca'}}}),
  ]});
  assert.deepEqual(numbers(section), [1]);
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
