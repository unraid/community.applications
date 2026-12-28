const { test } = require('./chatty.cjs');
const { assert } = require('./chatty.cjs');
const check = require('../scripts/check-next-pr-files.cjs');

const repo = {full_name: 'unraid/community.applications'};
const pr = {base: {repo, ref: 'next'}, head: {repo, ref: 'feature'}, user: {login: 'maintainer'}, changed_files: 1};
const installer = {filename: 'plugins/community.applications.plg', status: 'modified'};
const archive = {filename: 'archive/community.applications-next-2026.12.16-x86_64-1.txz', status: 'added'};
const manifest = {filename: 'source/community.applications/usr/local/emhttp/plugins/community.applications/ca.md5', status: 'modified'};

test('ordinary source PR may change other files', () => {
  assert.doesNotThrow(() => check(pr, [{filename: 'source/example.php', status: 'modified'}]), 'an ordinary pull request may change source files');
});
test('ordinary PR cannot change any plugin installer', () => {
  assert.throws(() => check(pr, [installer]), /Only the generated package PR/, 'an ordinary pull request may not change the CA installer');
  assert.throws(() => check(pr, [{filename: 'plugins/ca.spotlight.editor.plg', status: 'modified'}]),
    /Only the generated package PR/, 'an ordinary pull request may not change another installer');
  assert.throws(() => check(pr, [{filename: 'plugins/community.applications.txt',
    previous_filename: 'plugins/community.applications.plg', status: 'renamed'}]),
    /Only the generated package PR/, 'an ordinary pull request may not rename an installer');
});
test('generated bot PR can update only the package files', () => {
  const bot = {...pr, head: {repo, ref: 'automation/next-package'}, user: {login: 'github-actions[bot]'}, changed_files: 3};
  assert.doesNotThrow(() => check(bot, [manifest, archive, installer]), 'the package pull request may change the manifest, archive and installer');
  assert.doesNotThrow(() => check({...bot, changed_files: 4}, [manifest, archive, installer,
    {filename: 'plugins/CHANGES.md', status: 'modified'}]), 'the package pull request may also change the pending notes');
  assert.doesNotThrow(() => check({...bot, changed_files: 2}, [archive, installer]), 'the package pull request may leave the manifest alone');
  assert.throws(() => check({...bot, changed_files: 4}, [manifest, archive, installer,
    {filename: 'source/example.php', status: 'modified'}]), /Unexpected file/, 'the package pull request may not change source files');
  assert.throws(() => check({...bot, changed_files: 2}, [manifest, installer]), /one TXZ/, 'the package pull request must have an archive');
  const release = {...archive, filename: archive.filename.replace('-next-', '-')};
  assert.throws(() => check({...bot, changed_files: 2}, [release, installer]), /Unexpected file/, 'a release archive is refused in a package for next');
});
test('generated branch or author alone is not an exception', () => {
  const bot = {...pr, head: {repo, ref: 'automation/next-package'}, user: {login: 'github-actions[bot]'}, changed_files: 2};
  assert.throws(() => check({...bot, head: {...bot.head, repo: {full_name: 'fork/repo'}}}, [archive, installer]),
    /Only the generated package PR/, 'the same branch name in a fork is refused');
  assert.throws(() => check({...bot, user: {login: 'maintainer'}}, [archive, installer]),
    /Only the generated package PR/, 'the same branch from a person is refused');
  assert.throws(() => check({...bot, base: {repo, ref: 'feat/example'}}, [archive, installer]),
    /Only the generated package PR/, 'the same branch into another base is refused');
  assert.throws(() => check({...bot, changed_files: 3}, [archive, installer]), /every changed PR file/, 'a file list that is not complete is refused');
});
