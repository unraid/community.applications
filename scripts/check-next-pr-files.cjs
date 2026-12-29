// The files that the generated package PR into next may change. The protected-files check keeps installers out of other PRs.
module.exports = function checkNextPrFiles(pr, files) {
  if (pr.changed_files !== files.length) {
    throw new Error('Could not inspect every changed PR file.');
  }
  const plugins = files.filter(file => file.filename.endsWith('.plg') ||
    file.previous_filename?.endsWith('.plg'));
  if (!plugins.length) return;

  const repo = pr.base.repo.full_name.toLowerCase();
  if (pr.base.ref !== 'next' || pr.head.ref !== 'automation/next-package' ||
      pr.head.repo?.full_name.toLowerCase() !== repo ||
      pr.user.login !== 'github-actions[bot]') {
    throw new Error('Only the generated package PR into next may change .plg files.');
  }

  const manifest = 'source/community.applications/usr/local/emhttp/plugins/community.applications/ca.md5';
  const installer = 'plugins/community.applications.plg';
  const notes = 'plugins/CHANGES.md';
  const archive = /^archive\/community\.applications-next-\d{4}\.\d{2}\.\d{2}[a-z]*-x86_64-1\.txz$/;
  let archives = 0;
  let installers = 0;
  for (const file of files) {
    if ([manifest, notes].includes(file.filename) && file.status === 'modified') continue;
    if (file.filename === installer && file.status === 'modified') {
      installers++;
      continue;
    }
    if (archive.test(file.filename) && file.status === 'added') {
      archives++;
      continue;
    }
    throw new Error(`Unexpected file in generated package PR: ${file.filename}`);
  }
  if (installers !== 1 || archives !== 1) {
    throw new Error('Generated package PR must modify the main installer and add one TXZ.');
  }
};
