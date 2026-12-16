const test = require('node:test');
const assert = require('node:assert/strict');
const maintain = require('../scripts/maintain-next-promotion.cjs');
const {replaceSection, overview} = maintain;
const START = '<!-- ca-next-promotion:start -->';
const END = '<!-- ca-next-promotion:end -->';
const repository = {full_name: 'example/ca'};
const pr = (number, sha, extra = {}) => ({number, title: `Fix ${number}`, body: `## Summary\n\nA short overview for ${number}.`,
  merged_at: '2026-12-10T00:00:00Z', merge_commit_sha: sha, base: {ref: 'next', repo: repository}, ...extra});
function fixture({commits = ['one'], associated = {one: [pr(1, 'one')]}, existing = null, changes = true} = {}) {
  const writes = [], seen = [];
  let branchReads = 0;
  const github = {rest: {repos: {
    async getBranch({branch}) { branchReads++; return {data: {commit: {sha: branch}}}; },
    async compareCommitsWithBasehead({page, basehead}) {
      assert.equal(basehead, 'beta...next'); seen.push(page);
      return {data: {ahead_by: commits.length, files: changes ? [{}] : [], commits: commits.slice((page - 1) * 100, page * 100).map(sha => ({sha}))}};
    },
    async listPullRequestsAssociatedWithCommit({commit_sha}) { return associated[commit_sha] || []; },
  }, pulls: {
    async list(args) { assert.equal(args.base, 'beta'); assert.equal(args.head, 'example:next'); return existing ? [existing] : []; },
    async get() { return {data: existing}; },
    async create(args) { writes.push({type: 'create', ...args}); return {data: {number: 178}}; },
    async update(args) { writes.push({type: 'update', ...args}); return {data: {number: args.pull_number}}; },
  }}, async paginate(fn, args) { assert.equal(args.per_page, 100); return fn(args); }};
  return {github, context: {repo: {owner: 'example', repo: 'ca'}}, core: {info() {}}, writes, seen, reads: () => branchReads};
}
const open = body => ({number: 178, state: 'open', body, title: 'Keep my title', draft: true, node_id: 'PR_178',
  base: {ref: 'beta'}, head: {ref: 'next', repo: repository}});

test('creates a draft next-to-beta PR with links and a short overview', async () => {
  const f = fixture(); const result = await maintain(f);
  assert.equal(result.action, 'create');
  assert.equal(f.writes[0].draft, true);
  assert.equal(f.writes[0].head, 'next'); assert.equal(f.writes[0].base, 'beta');
  assert.match(f.writes[0].body, /\[#1 — Fix 1\]\(https:\/\/github.com\/example\/ca\/pull\/1\)/);
  assert.match(f.writes[0].body, /A short overview for 1/);
});

test('adopts an existing PR, preserves title/draft and human notes, and is idempotent', async () => {
  const existing = open('Original overview\n\n## Integration\nUnresolved conflicts.');
  const f = fixture({existing}); await maintain(f);
  assert.equal(f.writes.length, 1); assert.equal(f.writes[0].type, 'update');
  assert.equal(f.writes[0].title, undefined); assert.equal(f.writes[0].draft, undefined);
  assert.ok(f.writes[0].body.startsWith(existing.body));
  existing.body = f.writes[0].body + '\nKeep this later note.';
  f.writes.length = 0;
  assert.equal((await maintain(f)).action, 'none');
  assert.equal(f.writes.length, 0);
});

test('replaces only the managed section and preserves edits read just before writing', async () => {
  const f = fixture({existing: open('Old listing')});
  f.github.rest.pulls.get = async () => ({data: open(`New human note\n${START}\nold\n${END}\nFooter`)});
  await maintain(f);
  assert.ok(f.writes[0].body.startsWith('New human note\n'));
  assert.ok(f.writes[0].body.endsWith('\nFooter'));
  assert.equal(f.writes[0].body.split(START).length, 2);
});

test('paginates comparison beyond 100 commits, deduplicates PRs, excludes beta/already promoted/unmerged PRs', async () => {
  const commits = Array.from({length: 101}, (_, i) => `sha${i}`);
  const included = pr(7, 'sha100');
  const f = fixture({commits, associated: {
    sha0: [included, pr(8, 'not-ahead'), pr(9, 'sha0', {merged_at: null}), pr(10, 'sha0', {base: {ref: 'beta', repo: repository}})],
    sha100: [included],
  }});
  const result = await maintain({...f, dryRun: true});
  assert.deepEqual(f.seen, [1, 2]); assert.deepEqual(result.prs, [7]); assert.equal(f.writes.length, 0);
});

test('does not create an empty promotion; direct commits still get a comparison link', async () => {
  for (const args of [{commits: []}, {changes: false}]) {
    const f = fixture(args); assert.equal((await maintain(f)).action, 'none'); assert.equal(f.writes.length, 0);
  }
  const f = fixture({associated: {}}); await maintain(f);
  assert.match(f.writes[0].body, /No merged-into-next PRs/);
  assert.match(f.writes[0].body, /compare\/beta\.\.\.next/);
});

test('rejects moving branches and closed or retargeted PRs before any write', async () => {
  const f = fixture(); let reads = 0;
  f.github.rest.repos.getBranch = async ({branch}) => ({data: {commit: {sha: ++reads > 2 ? 'changed' : branch}}});
  await assert.rejects(maintain(f), /Branches changed/); assert.equal(f.writes.length, 0);
  for (const current of [{...open('notes'), state: 'closed'}, {...open('notes'), base: {ref: 'master'}}]) {
    const g = fixture({existing: current}); await assert.rejects(maintain(g), /Promotion PR changed/); assert.equal(g.writes.length, 0);
  }
});

test('refuses malformed markers instead of destroying prose', () => {
  for (const body of [START, END, END + START, START + START + END]) {
    assert.throws(() => replaceSection(body, 'new'), /markers are malformed/);
  }
});

test('summaries treat HTML, mentions, markdown and shell syntax as inert text', async () => {
  assert.equal(overview({body: '## Summary\n\nKeep `start` and **button**.\n\n<!-- This is an auto-generated comment: release notes -->\nBot notes'}), 'Keep start and button.');
  const f = fixture({associated: {one: [pr(1, 'one', {title: '[click](https://bad.test) @team <b>title</b>', body: '$(touch sentinel) @team <img src=x>'})]}});
  await maintain(f);
  const body = f.writes[0].body;
  assert.ok(!body.includes('https://bad.test')); assert.ok(!body.includes('<img')); assert.ok(!body.includes('@team'));
  assert.match(body, /\$\(touch sentinel\)/);
});


test('summaries handle headings without blank lines and preserve identifier underscores', () => {
  assert.equal(overview({body: '## Summary\nForward `CA_PATHS` to callers.\n\n## Validation\nTests passed.'}), 'Forward CA&#95;PATHS to callers.');
  const summary = overview({body: 'A readable overview '.repeat(30)});
  assert.ok(summary.endsWith('…'));
  assert.ok(summary.length <= 240);
});


test('preserves human edits made during final branch validation', async () => {
  let latestBody = 'Original human notes';
  const f = fixture({existing: open(latestBody)});
  let reads = 0;
  f.github.rest.repos.getBranch = async ({branch}) => {
    if (++reads === 3) latestBody += '\nNEW HUMAN NOTE';
    return {data: {commit: {sha: branch}}};
  };
  f.github.rest.pulls.get = async () => ({data: open(latestBody)});
  await maintain(f);
  assert.ok(f.writes[0].body.includes('NEW HUMAN NOTE'), 'Human edit during branch checks must survive');
});


test('returns ready promotion PRs to draft even when the description is unchanged', async () => {
  const existing = open('Human notes');
  const initial = fixture({existing});
  existing.body = (await maintain({...initial, dryRun: true})).body;
  existing.draft = false;
  const f = fixture({existing});
  const conversions = [];
  f.github.graphql = async (query, variables) => {
    assert.match(query, /convertPullRequestToDraft/);
    assert.deepEqual(variables, {id: 'PR_178'});
    conversions.push(variables.id);
    existing.draft = true;
    return {convertPullRequestToDraft: {pullRequest: {isDraft: true}}};
  };
  await maintain({...f, dryRun: true});
  assert.equal(conversions.length, 0, 'Dry runs never change draft state');
  await maintain(f);
  assert.deepEqual(conversions, ['PR_178']);
  assert.equal(f.writes.length, 0, 'No body rewrite needed');
  await maintain(f);
  assert.equal(conversions.length, 1, 'Already-draft PRs need no conversion');
});

test('draft conversion failure stops the description update', async () => {
  const f = fixture({existing: {...open('Human notes'), draft: false}});
  f.github.graphql = async () => {throw new Error('Conversion denied');};
  await assert.rejects(maintain(f), /Conversion denied/);
  assert.equal(f.writes.length, 0);
});

test('a source merge returns a ready promotion PR to draft without rewriting it', async () => {
  const none = fixture();
  await maintain.draftPromotion(none);
  assert.equal(none.writes.length, 0, 'No promotion PR: nothing to do');
  const f = fixture({existing: {...open('Human notes'), draft: false}});
  const conversions = [];
  f.github.graphql = async (query, {id}) => {
    conversions.push(id);
    return {convertPullRequestToDraft: {pullRequest: {isDraft: true}}};
  };
  await maintain.draftPromotion(f);
  assert.deepEqual(conversions, ['PR_178']);
  assert.equal(f.writes.length, 0);
});
