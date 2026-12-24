const {test} = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const reconcile = require('../scripts/reconcile-next-action.cjs');

test('trigger works from next without a default-branch workflow', () => {
  const yaml = fs.readFileSync(path.join(__dirname, '../.github/workflows/next-promotion-pr.yml'), 'utf8');
  assert.match(yaml, /^  push:\n    branches: \[next\]/m);
  assert.match(yaml, /^  eligible:\n    if: >-\n      github\.event_name == 'workflow_dispatch' \|\|\n      github\.event_name == 'push'\n    runs-on/m);
  assert.doesNotMatch(yaml, /^  pull_request/m);
  assert.match(yaml, /  maintain:\n    needs: eligible\n    if: needs\.eligible\.outputs\.action != 'none'/);
  const eligible = yaml.split('  eligible:')[1].split('  maintain:')[0];
  assert.doesNotMatch(eligible, /concurrency:/);
  assert.match(yaml, /      cancel-in-progress: false\n(?:      #.*\n)*      queue: max\n/);
  assert.match(yaml, /!cancelled\(\) && steps\.reconcile\.outputs\.promote == 'true'/);
});

test('every pull request runs the required lint, test and memory checks, whatever its target', () => {
  const yaml = fs.readFileSync(path.join(__dirname, '../.github/workflows/tests.yml'), 'utf8');
  // No branch or path filter: it would leave a required check waiting forever.
  assert.match(yaml, /^on:\n  pull_request:\n(?:    #.*\n)*    types: \[opened, synchronize, reopened, edited\]\n\npermissions:\n  contents: read\n/m);
  // Only the installer rule is skipped, and only where promotions and releases change installers.
  assert.deepEqual(yaml.match(/^ +if: .+$/gm), ["        if: github.base_ref != 'beta' && github.base_ref != 'master'"]);
  assert.match(yaml, /- name: Restrict plugin installers to the generated package PR\n        if: /);
  // Both jobs use the same Unraid web files.
  const dockerfile = fs.readFileSync(path.join(__dirname, 'container/Dockerfile'), 'utf8');
  assert.equal(yaml.match(/repository: unraid\/webgui\n +ref: (\w+)/)[1], dockerfile.match(/WEBGUI_COMMIT=(\w+)/)[1]);
  for (const job of ['lint', 'test', 'memory']) assert.match(yaml, new RegExp(`^  ${job}:\\n    runs-on:`, 'm'));
  assert.doesNotMatch(yaml, /continue-on-error|^    (if|name):/m);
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
test('merged source PR opens a package PR, including a fork head', async () => {
  assert.equal(await check([{...merged, head: {repo: {full_name: 'contributor/fork'}}}]), 'package');
});
test('merged generated package PR refreshes promotion without another package', async () => {
  const head = {ref: 'automation/next-package', repo: {full_name: 'unraid/community.applications'}};
  const user = {login: 'github-actions[bot]'};
  assert.equal(await check([{...merged, head, user}]), 'promotion');
  assert.equal(await check([{...merged, head, user: {login: 'collaborator'}}]), 'package');
  assert.equal(await check([{...merged, user, head: {...head, repo: {full_name: 'contributor/fork'}}}]), 'package');
});
test('direct commit and previously merged commit associations skip publication', async () => {
  assert.equal(await check([]), 'none');
  assert.equal(await check([{...merged, merge_commit_sha: 'older-sha'}]), 'none');
});
test('open promotion and merges to other branches or repositories skip publication', async () => {
  assert.equal(await check([{...merged, merged_at: null}]), 'none');
  assert.equal(await check([{...merged, base: {...merged.base, ref: 'beta'}}]), 'none');
  assert.equal(await check([{...merged, base: {...merged.base, repo: {full_name: 'other/repo'}}}]), 'none');
});
test('manual dispatch follows the current merge type; unrelated events skip', async () => {
  assert.equal(await check([merged], {...context, eventName: 'workflow_dispatch'}), 'package');
  assert.equal(await check([{...merged, user: {login: 'github-actions[bot]'}, head: {ref: 'automation/next-package', repo: {full_name: 'unraid/community.applications'}}}],
    {...context, eventName: 'workflow_dispatch'}), 'promotion');
  assert.equal(await check([], {...context, eventName: 'workflow_dispatch'}), 'none');
  assert.equal(await check([merged], {...context, eventName: 'pull_request'}), 'none');
  assert.equal(await check([merged], {...context, ref: 'refs/heads/beta'}), 'none');
  assert.equal(await check([merged], {...context, payload: {deleted: true}}), 'none');
});
test('API failure fails closed rather than publishing', async () => {
  const github = {rest: {repos: {}}, paginate: async () => { throw new Error('API unavailable'); }};
  await assert.rejects(require('../scripts/should-maintain-next.cjs')({github, context}), /API unavailable/);
});
test('queued source and package merges reconcile without losing either action', () => {
  assert.deepEqual(reconcile('package', 'source-a', 'promotion', 'package-b'),
    {packageSha: 'source-a', promote: true});
  assert.deepEqual(reconcile('promotion', 'package-a', 'package', 'source-b'),
    {packageSha: 'source-b', promote: true});
  assert.deepEqual(reconcile('package', 'source-a', 'package', 'source-b'),
    {packageSha: 'source-b', promote: false});
  assert.deepEqual(reconcile('promotion', 'package-a', 'promotion', 'package-b'),
    {packageSha: '', promote: true});
});

test('reconcile step keeps the repository from the Actions context getter', async () => {
  const yaml = fs.readFileSync(path.join(__dirname, '../.github/workflows/next-promotion-pr.yml'), 'utf8');
  const script = yaml.split('id: reconcile')[1].split('script: |\n')[1].split('\n      - name:')[0];
  class Context {
    payload = {};
    sha = 'source-a';
    get repo() { return context.repo; }
  }
  const asked = [];
  const github = {rest: {repos: {}}, paginate: async (method, args) => { asked.push(`${args.owner}/${args.repo}`); return []; }};
  const load = name => require(path.join(__dirname, '..', name));
  const env = {env: {CA_NEXT_BASE_SHA: 'head', CA_EVENT_ACTION: 'package'}};
  const AsyncFunction = (async () => {}).constructor;
  await new AsyncFunction('github', 'context', 'core', 'require', 'process', script)(
    github, new Context(), {setOutput() {}, info() {}}, load, env);
  assert.deepEqual(asked, ['unraid/community.applications']);
});
