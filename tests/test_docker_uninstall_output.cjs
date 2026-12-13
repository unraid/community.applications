// Run with: node tests/test_docker_uninstall_output.cjs (requires PHP).
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const {spawnSync} = require('node:child_process');
const script = fs.readFileSync(path.join(__dirname, '../source/community.applications/usr/local/emhttp/plugins/community.applications/scripts/uninstallDocker.php'), 'utf8');
const start = script.indexOf('function uninstallDockerWrite(');
const end = script.indexOf('\n// Complete the task sheet', start);
assert.ok(start >= 0 && end > start);
const writer = script.slice(start, end);
function run(nchan) {
  const result = spawnSync('php', [], {encoding: 'utf8', input: `<?php
$nchan = ${nchan ? 'true' : 'false'};
function publish($channel, $message, $length, $abort) {
 echo json_encode([$channel, $message, $length, $abort])."\\n";
}
${writer}
uninstallDockerWrite('Removing container: example');
uninstallDockerWrite('Error: <example> & "details"');
`});
  assert.equal(result.status, 0, result.stderr);
  assert.equal(result.stderr, '');
  return result.stdout;
}
const records = run(true).trim().split('\n').map(JSON.parse);
assert.equal(records.length, 3);
assert.equal(records[0][1], "<p class='logLine'></p>");
let hasLogLine = false;
let rendered = '';
for (const [channel, message, length, abort] of records) {
  assert.equal(channel, 'docker');
  assert.equal(length, 1);
  assert.equal(abort, false);
  if (message === "<p class='logLine'></p>") hasLogLine = true;
  else {
    const [command, text] = message.split('\0');
    assert.equal(command, 'addLog');
    assert.ok(hasLogLine, 'addLog needs an initialized output element');
    rendered += text + '<br>';
  }
}
assert.equal(rendered, 'Removing container: example<br>Error: &lt;example&gt; &amp; &quot;details&quot;<br>');
assert.ok(script.includes("publish('docker', '_DONE_', 1, false)"));
assert.equal(run(false), 'Removing container: example\nError: <example> & "details"\n');
console.log('Docker uninstall output protocol tests passed');
