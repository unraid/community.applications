// Invoked by actions/github-script; PR text is data, never executable code.
const START = '<!-- ca-next-promotion:start -->';
const END = '<!-- ca-next-promotion:end -->';
const TITLE = 'chore: promote next to beta';

function plain(text, limit = 240) {
  let clean = String(text || '').replace(/<!--[\s\S]*?-->/g, '')
    .replace(/<[^>]*>/g, '').replace(/\[([^\]]*)\]\([^)]*\)/g, '$1')
    .replace(/[`*~]/g, '').replace(/\s+/g, ' ').trim();
  if (clean.length > limit) clean = clean.slice(0, limit - 1).replace(/\s+\S*$/, '') + '…';
  return clean.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;')
    .replace(/\[/g, '&#91;').replace(/\]/g, '&#93;').replace(/@/g, '&#64;').replace(/_/g, '&#95;');
}

function overview(pr) {
  // Prefer the first prose paragraph, not checklists, headings, or bot release notes.
  const body = (pr.body || '').split('<!-- This is an auto-generated comment:')[0]
    .replace(/<!--[\s\S]*?-->/g, '').replace(/```[\s\S]*?```/g, '')
    .replace(/^#{1,6}\s+.*$/gm, '');
  const paragraph = body.split(/\n\s*\n/).map(part => part.trim()).find(part =>
    part && !/^(?:#|[-*+]\s|\d+\.|<|\|)/.test(part));
  return plain(paragraph || 'See the linked PR for details.');
}

function replaceSection(body, section, start = START, end = END) {
  body = body || '';
  const starts = body.split(start).length - 1;
  const ends = body.split(end).length - 1;
  if (!starts && !ends) return `${body.trimEnd()}${body ? '\n\n' : ''}${section}\n`;
  if (starts !== 1 || ends !== 1 || body.indexOf(end) < body.indexOf(start)) {
    throw new Error('PR description markers are malformed; refusing to overwrite human notes.');
  }
  return body.slice(0, body.indexOf(start)) + section + body.slice(body.indexOf(end) + end.length);
}

function sectionFor({repo, baseSha, headSha, commits, prs, hasChanges}) {
  const root = `https://github.com/${repo}`;
  const lines = [START, '## Automatically updated promotion overview', '',
    `Promotes \`next\` into \`beta\`. [Compared commits](${root}/compare/${baseSha}...${headSha}): ${commits.length} commit(s) ahead of beta.`, '',
    'This lists merged PRs whose merge commits are in next but not beta. It describes branch history; equivalent fixes may already exist in beta.', ''];
  if (!hasChanges) lines.push('There is currently no file difference to promote.', '');
  if (prs.length) {
    for (const pr of prs) {
      lines.push(`- **[#${pr.number} — ${plain(pr.title, 160)}](${root}/pull/${pr.number}):** ${overview(pr)}`);
    }
  } else lines.push('No merged-into-next PRs were found in this comparison. Check the commit comparison for direct commits.');
  lines.push('', 'Direct commits and merges from other branches are visible in the comparison above.', '',
    'This description is generated from PR titles and descriptions, not a new code review. Integration conflicts, CI, browser validation, and promotion-wide challenge signoff still require review. Nothing is merged automatically.', END);
  return lines.join('\n');
}

async function findPromotion(github, repo) {
  const fullName = `${repo.owner}/${repo.repo}`;
  const open = await github.paginate(github.rest.pulls.list, {
    ...repo, state: 'open', base: 'beta', head: `${repo.owner}:next`, per_page: 100,
  });
  const existing = open.filter(pr => pr.head.repo?.full_name === fullName && pr.head.ref === 'next');
  if (existing.length > 1) throw new Error('Multiple next-to-beta PRs found; refusing to choose one.');
  return existing[0];
}

async function returnToDraft(github, core, pr) {
  if (pr.draft) return;
  const converted = await github.graphql(`mutation($id: ID!) {
    convertPullRequestToDraft(input: {pullRequestId: $id}) { pullRequest { isDraft } }
  }`, {id: pr.node_id});
  if (!converted.convertPullRequestToDraft?.pullRequest?.isDraft) {
    throw new Error('GitHub did not confirm draft state for the PR.');
  }
  core.info(`Returned PR #${pr.number} to draft.`);
}

// next has source that is not packaged yet, so a ready promotion PR is no longer ready.
async function draftPromotion({github, context, core}) {
  const pr = await findPromotion(github, context.repo);
  if (pr) await returnToDraft(github, core, pr);
}

async function maintain({github, context, core, dryRun = false}) {
  const repo = context.repo;
  const fullName = `${repo.owner}/${repo.repo}`;
  const branch = async name => (await github.rest.repos.getBranch({...repo, branch: name})).data.commit.sha;
  const [baseSha, headSha] = await Promise.all([branch('beta'), branch('next')]);
  const commits = [];
  let hasChanges = false;
  for (let page = 1; ; page++) {
    const {data} = await github.rest.repos.compareCommitsWithBasehead({
      ...repo, basehead: `${baseSha}...${headSha}`, per_page: 100, page,
    });
    if (page === 1) hasChanges = data.ahead_by > 0 && data.files.length > 0;
    commits.push(...data.commits);
    if (data.commits.length < 100) break;
  }
  const existing = await findPromotion(github, repo);
  if (!existing && !hasChanges) {
    core.info('No file changes to promote; no PR created.');
    return {action: 'none'};
  }
  const ahead = new Set(commits.map(commit => commit.sha));
  const merged = new Map();
  for (const commit of commits) {
    const associated = await github.paginate(github.rest.repos.listPullRequestsAssociatedWithCommit, {
      ...repo, commit_sha: commit.sha, per_page: 100,
    });
    for (const pr of associated) {
      if (pr.merged_at && pr.base.ref === 'next' && pr.base.repo?.full_name === fullName && ahead.has(pr.merge_commit_sha)) {
        merged.set(pr.number, pr);
      }
    }
  }
  const prs = [...merged.values()].sort((a, b) => a.merged_at.localeCompare(b.merged_at) || a.number - b.number);
  const section = sectionFor({repo: fullName, baseSha, headSha, commits, prs, hasChanges});
  const [latestBase, latestHead] = await Promise.all([branch('beta'), branch('next')]);
  if (latestBase !== baseSha || latestHead !== headSha) throw new Error('Branches changed while collecting history; rerun for a consistent overview.');
  // Fetch the body after all other reads; GitHub has no atomic compare-and-swap for PR bodies.
  const current = existing ? (await github.rest.pulls.get({...repo, pull_number: existing.number})).data : null;
  if (current && (current.state !== 'open' || current.base.ref !== 'beta' || current.head.ref !== 'next' || current.head.repo?.full_name !== fullName)) {
    throw new Error('Promotion PR changed while collecting history; rerun against the current branches.');
  }
  const body = replaceSection(current?.body ?? '## Summary\n\nPromote the current next changes into beta for integration testing.\n\n## Integration notes\n\nAdd reviewer notes here; automation preserves text outside its marked overview.', section);
  if (body.length > 60000) throw new Error('Promotion description is too long; refusing to truncate history or notes.');
  if (dryRun) return {action: current ? 'update' : 'create', number: current?.number, body, prs: prs.map(pr => pr.number)};
  if (current) {
    await returnToDraft(github, core, current);
    if (current.body === body) { core.info(`PR #${current.number} is already current.`); return {action: 'none', number: current.number}; }
    await github.rest.pulls.update({...repo, pull_number: current.number, body});
    core.info(`Updated promotion PR #${current.number}.`);
    return {action: 'update', number: current.number};
  }
  const {data} = await github.rest.pulls.create({...repo, head: 'next', base: 'beta', title: TITLE, body, draft: true});
  core.info(`Created promotion PR #${data.number}.`);
  return {action: 'create', number: data.number};
}

module.exports = maintain;
module.exports.replaceSection = replaceSection;
module.exports.overview = overview;
module.exports.plain = plain;
module.exports.draftPromotion = draftPromotion;
module.exports.returnToDraft = returnToDraft;
