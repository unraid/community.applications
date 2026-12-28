const { test } = require('./chatty.cjs');
const { assert } = require('./chatty.cjs');
const fs = require('node:fs');
const path = require('node:path');
const reconcile = require('../scripts/reconcile-next-action.cjs');

test('trigger works from next without a default-branch workflow', () => {
  const yaml = fs.readFileSync(path.join(__dirname, '../.github/workflows/next-promotion-pr.yml'), 'utf8');
  assert.match(yaml, /^  push:\n    branches: \[next\]/m, 'the workflow runs on pushes to next');
  assert.match(yaml, /^  eligible:\n    if: >-\n      github\.event_name == 'workflow_dispatch' \|\|\n      github\.event_name == 'push'\n    runs-on/m, 'only pushes and manual runs are considered');
  assert.doesNotMatch(yaml, /^  pull_request/m, 'pull requests do not start the workflow');
  assert.match(yaml, /  maintain:\n    needs: eligible\n    if: needs\.eligible\.outputs\.action != 'none'/, 'the main job is skipped when there is nothing to do');
  const eligible = yaml.split('  eligible:')[1].split('  maintain:')[0];
  assert.doesNotMatch(eligible, /concurrency:/, 'the first job never waits for another run');
  assert.match(yaml, /      cancel-in-progress: false\n(?:      #.*\n)*      queue: max\n/, 'runs wait for each other and none is dropped');
  assert.match(yaml, /!cancelled\(\) && steps\.reconcile\.outputs\.promote == 'true'/, 'the promotion is updated even when an earlier step failed');
});

test('every pull request runs the required lint, test and memory checks, whatever its target', () => {
  const yaml = fs.readFileSync(path.join(__dirname, '../.github/workflows/tests.yml'), 'utf8');
  // No branch or path filter: it would leave a required check waiting forever.
  assert.match(yaml, /^on:\n  pull_request:\n(?:    #.*\n)*    types: \[opened, synchronize, reopened, edited\]\n\npermissions:\n  contents: read\n/m, 'the checks run for every pull request, whatever its base or files');
  // Only the installer rule is skipped, and only where promotions and releases change installers.
  assert.deepEqual(yaml.match(/^ +if: .+$/gm), ["        if: github.base_ref != 'beta' && github.base_ref != 'master'"], 'the only condition is the one for installers on beta and master');
  assert.match(yaml, /- name: Restrict plugin installers to the generated package PR\n        if: /, 'that condition belongs to the installer rule');
  // Both jobs use the same Unraid web files.
  const dockerfile = fs.readFileSync(path.join(__dirname, 'container/Dockerfile'), 'utf8');
  assert.equal(yaml.match(/repository: unraid\/webgui\n +ref: (\w+)/)[1], dockerfile.match(/WEBGUI_COMMIT=(\w+)/)[1], 'the tests and the container use the same webgui commit');
  for (const job of ['lint', 'test', 'memory']) assert.match(yaml, new RegExp(`^  ${job}:\\n    runs-on:`, 'm'), `the ${job} job exists under the name that is required`);
  assert.doesNotMatch(yaml, /continue-on-error|^    (if|name):/m, 'no job can fail unnoticed, be skipped or be renamed');
});

const context = {eventName: 'push', ref: 'refs/heads/next', sha: 'merge-sha', payload: {}, repo: {owner: 'unraid', repo: 'community.applications'}};
const merged = {merged_at: '2026-12-11T07:11:30Z', merge_commit_sha: 'merge-sha', base: {ref: 'next', repo: {full_name: 'unraid/community.applications'}}};
async function check(prs, ctx = context) {
  const github = {rest: {repos: {listPullRequestsAssociatedWithCommit: 'associated'}}, paginate: async (method, args) => {
    assert.equal(method, 'associated', 'the pull requests of the commit are looked up');
    assert.equal(args.commit_sha, ctx.sha, 'the pushed commit is the one looked up');
    return prs;
  }};
  return require('../scripts/should-maintain-next.cjs')({github, context: ctx});
}
test('merged source PR opens a package PR, including a fork head', async () => {
  assert.equal(await check([{...merged, head: {repo: {full_name: 'contributor/fork'}}}]), 'package', 'a merged pull request from a fork builds a package');
});
test('merged generated package PR refreshes promotion without another package', async () => {
  const head = {ref: 'automation/next-package', repo: {full_name: 'unraid/community.applications'}};
  const user = {login: 'github-actions[bot]'};
  assert.equal(await check([{...merged, head, user}]), 'promotion', 'the merged package only updates the promotion');
  assert.equal(await check([{...merged, head, user: {login: 'collaborator'}}]), 'package', 'the package branch from a person builds a package');
  assert.equal(await check([{...merged, user, head: {...head, repo: {full_name: 'contributor/fork'}}}]), 'package', 'the package branch of a fork builds a package');
});
test('direct commit and previously merged commit associations skip publication', async () => {
  assert.equal(await check([]), 'none', 'a direct commit does nothing');
  assert.equal(await check([{...merged, merge_commit_sha: 'older-sha'}]), 'none', 'a pull request merged by an earlier commit does nothing');
});
test('open promotion and merges to other branches or repositories skip publication', async () => {
  assert.equal(await check([{...merged, merged_at: null}]), 'none', 'an open pull request does nothing');
  assert.equal(await check([{...merged, base: {...merged.base, ref: 'beta'}}]), 'none', 'a merge into beta does nothing');
  assert.equal(await check([{...merged, base: {...merged.base, repo: {full_name: 'other/repo'}}}]), 'none', 'a merge in another repository does nothing');
});
test('manual dispatch follows the current merge type; unrelated events skip', async () => {
  assert.equal(await check([merged], {...context, eventName: 'workflow_dispatch'}), 'package', 'a manual run after a source merge builds a package');
  assert.equal(await check([{...merged, user: {login: 'github-actions[bot]'}, head: {ref: 'automation/next-package', repo: {full_name: 'unraid/community.applications'}}}],
    {...context, eventName: 'workflow_dispatch'}), 'promotion', 'a manual run after a package merge updates the promotion');
  assert.equal(await check([], {...context, eventName: 'workflow_dispatch'}), 'none', 'a manual run without a merge does nothing');
  assert.equal(await check([merged], {...context, eventName: 'pull_request'}), 'none', 'a pull request event does nothing');
  assert.equal(await check([merged], {...context, ref: 'refs/heads/beta'}), 'none', 'a push to beta does nothing');
  assert.equal(await check([merged], {...context, payload: {deleted: true}}), 'none', 'deleting the branch does nothing');
});
test('API failure fails closed rather than publishing', async () => {
  const github = {rest: {repos: {}}, paginate: async () => { throw new Error('API unavailable'); }};
  await assert.rejects(require('../scripts/should-maintain-next.cjs')({github, context}), /API unavailable/, 'an unreachable API stops the run');
});
test('queued source and package merges reconcile without losing either action', () => {
  assert.deepEqual(reconcile('package', 'source-a', 'promotion', 'package-b'),
    {packageSha: 'source-a', promote: true}, 'a package merge after a source merge keeps both actions');
  assert.deepEqual(reconcile('promotion', 'package-a', 'package', 'source-b'),
    {packageSha: 'source-b', promote: true}, 'a source merge after a package merge keeps both actions');
  assert.deepEqual(reconcile('package', 'source-a', 'package', 'source-b'),
    {packageSha: 'source-b', promote: false}, 'of two source merges only the newest is packaged');
  assert.deepEqual(reconcile('promotion', 'package-a', 'promotion', 'package-b'),
    {packageSha: '', promote: true}, 'two package merges only update the promotion');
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
  assert.deepEqual(asked, ['unraid/community.applications'], 'the lookup names the right repository');
});
