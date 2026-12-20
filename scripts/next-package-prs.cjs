// Describe the PRs contained in the generated package. PR text is data, never executable code.
const fs = require('node:fs');
const {execFileSync} = require('node:child_process');
const {plain, replaceSection} = require('./maintain-next-promotion.cjs');
const START = '<!-- ca-next-package:start -->';
const END = '<!-- ca-next-package:end -->';
const INSTALLER = 'plugins/community.applications.plg';
const PROMOTIONS = ['next>beta', 'beta>master'];
const runGit = (...args) => execFileSync('git', args, {encoding: 'utf8'}).trim();

// The installer on next records the last packaged merge, so everything after it is new.
async function describe({github, context, baseSha, git = runGit}) {
  const repo = context.repo;
  const fullName = `${repo.owner}/${repo.repo}`;
  const last = git('show', `${baseSha}:${INSTALLER}`).match(/<!-- next-merge: ([0-9a-f]{40}) -->/)?.[1];
  if (!last) throw new Error('The installer on next does not record the last packaged merge.');
  const commits = new Set(git('rev-list', `${last}..${baseSha}`).split('\n').filter(Boolean));
  const found = new Map();
  for (const sha of commits) {
    const associated = await github.paginate(github.rest.repos.listPullRequestsAssociatedWithCommit, {
      ...repo, commit_sha: sha, per_page: 100,
    });
    for (const pr of associated) {
      const generated = pr.user?.login === 'github-actions[bot]' && pr.head?.ref === 'automation/next-package';
      const promotion = pr.head?.repo?.full_name === fullName && PROMOTIONS.includes(`${pr.head.ref}>${pr.base.ref}`);
      // The base can be any branch: stacked PRs and beta fixes synced into next are contained too.
      if (pr.merged_at && !generated && !promotion &&
          pr.base.repo?.full_name === fullName && commits.has(pr.merge_commit_sha)) found.set(pr.number, pr);
    }
  }
  const prs = [...found.values()].sort((a, b) => a.merged_at.localeCompare(b.merged_at) || a.number - b.number);
  const root = `https://github.com/${fullName}`;
  // The promotion PR quotes the first paragraph, so it has to identify this package.
  return [START, `Update the next package to \`${baseSha.slice(0, 7)}\`.`, '', '## Included pull requests',
    `Merged since the last package ([compare](${root}/compare/${last}...${baseSha})):`, '',
    ...(prs.length ? prs.map(pr => `- [#${pr.number} — ${plain(pr.title, 160)}](${root}/pull/${pr.number})`) :
      ['No merged pull requests were found. Check the comparison for direct commits.']),
    END].join('\n');
}

module.exports = {describe, merge: (body, section) => replaceSection(body, section, START, END)};

// Usage: node next-package-prs.cjs <current-body-file> <section-file>
if (require.main === module) {
  const [body, section] = process.argv.slice(2).map(file => fs.readFileSync(file, 'utf8').trimEnd());
  process.stdout.write(module.exports.merge(body, section));
}
