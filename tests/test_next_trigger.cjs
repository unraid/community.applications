const {test} = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

test('trigger works from next without a default-branch workflow', () => {
  const yaml = fs.readFileSync(path.join(__dirname, '../.github/workflows/next-promotion-pr.yml'), 'utf8');
  assert.match(yaml, /^  push:\n    branches: \[next\]/m);
  assert.doesNotMatch(yaml, /^  pull_request_target:/m);
  assert.match(yaml, /  maintain:\n    needs: eligible\n    if: needs\.eligible\.outputs\.publish == 'true'/);
  const eligible = yaml.split('  eligible:')[1].split('  maintain:')[0];
  assert.doesNotMatch(eligible, /concurrency:/);
});

const context = {eventName: 'push', ref: 'refs/heads/next', sha: 'merge-sha', payload: {}, repo: {owner: 'unraid', repo: 'community.applications'}};
const merged = {merged_at: '2026-12-11T07:11:30Z', merge_commit_sha: 'merge-sha', base: {ref: 'next', repo: {full_name: 'unraid/community.applications'}}};
async function check(prs, ctx = context) {
  const github = {rest: {repos: {listPullRequestsAssociatedWithCommit: 'associated'}}, paginate: async (method, args) => {
    assert.equal(method, 'associated');
    assert.equal(args.commit_sha, ctx.sha);
    return prs;
  }};
  return require('../scripts/should-maintain-next.cjs')({github, context: ctx});
}
test('merged PR allows publication, including a fork head', async () => {
  assert.equal(await check([{...merged, head: {repo: {full_name: 'contributor/fork'}}}]), true);
});
test('direct commit and previously merged commit associations skip publication', async () => {
  assert.equal(await check([]), false);
  assert.equal(await check([{...merged, merge_commit_sha: 'older-sha'}]), false);
});
test('open promotion and merges to other branches or repositories skip publication', async () => {
  assert.equal(await check([{...merged, merged_at: null}]), false);
  assert.equal(await check([{...merged, base: {...merged.base, ref: 'beta'}}]), false);
  assert.equal(await check([{...merged, base: {...merged.base, repo: {full_name: 'other/repo'}}}]), false);
});
test('manual dispatch is allowed; unrelated events and deleted branches are not', async () => {
  assert.equal(await check([], {...context, eventName: 'workflow_dispatch'}), true);
  assert.equal(await check([merged], {...context, eventName: 'pull_request'}), false);
  assert.equal(await check([merged], {...context, ref: 'refs/heads/beta'}), false);
  assert.equal(await check([merged], {...context, payload: {deleted: true}}), false);
});
test('API failure fails closed rather than publishing', async () => {
  const github = {rest: {repos: {}}, paginate: async () => { throw new Error('API unavailable'); }};
  await assert.rejects(require('../scripts/should-maintain-next.cjs')({github, context}), /API unavailable/);
});
