// The lint check runs from inside its workflow file, so this test takes the script from there.
const test = require('node:test');
const assert = require('node:assert/strict');
const {execFileSync, spawnSync} = require('node:child_process');
const {mkdtempSync, readFileSync, rmSync, writeFileSync} = require('node:fs');
const {tmpdir} = require('node:os');
const {join} = require('node:path');

const workflow = readFileSync(join(__dirname, '../.github/workflows/lint.yml'), 'utf8');
const script = workflow.split(/ run: \|\n/)[1].replace(/^ {10}/gm, '');

const GOOD = {
	'a.php': '<?php echo 1;\n', 'a.page': 'Menu="x"\n---\n<?php if (1): ?>x<?php endif; ?>\n', 'a.html': '<p><?= 1 ?></p>\n',
	'a.js': 'const a = 1;\n', 'a.cjs': 'const a = 1;\n', 'a.py': 'a = 1\n', 'a.sh': 'echo 1\n',
	phpScript: '#!/usr/bin/php\n<?php echo 1;\n', nodeScript: '#!/usr/bin/env node\nconst a = 1;\n', 'with space': '#!/bin/bash\necho 1\n',
	LICENSE: 'if then fi (\n', 'a.md': 'function (\n',
};
const BROKEN = {
	'b.php': '<?php function ( {\n', 'b.page': 'Menu="x"\n---\n<?php if ( ?>\n', 'b.html': '<p><?php if ( ?></p>\n',
	'b.js': 'const = 1;\n', 'b.cjs': 'const = 1;\n', 'b.py': 'def b(:\n', 'b.sh': 'if then fi (\n',
	brokenPhp: '#!/usr/bin/php\n<?php function ( {\n', brokenNode: '#!/usr/bin/env node\nconst = 1;\n',
	brokenPython: '#!/usr/bin/env python3\ndef b(:\n', brokenSh: '#!/bin/sh\nif then fi (\n', 'b.mjs': 'const = 1;\n', 'broken hook': '#!/bin/bash\nif then fi (\n',
};

function lint(files) {
	const dir = mkdtempSync(join(tmpdir(), 'ca-lint-'));
	try {
		for (const [name, content] of Object.entries(files)) writeFileSync(join(dir, name), content);
		if (Object.keys(files).length) {
			execFileSync('git', ['init', '-q'], {cwd: dir});
			execFileSync('git', ['add', '-A'], {cwd: dir});
		}
		// GitHub runs "shell: bash" with these options.
		const {status, stdout} = spawnSync('bash', ['--noprofile', '--norc', '-eo', 'pipefail', '-c', script], {cwd: dir, encoding: 'utf8'});
		return {status, errors: [...stdout.matchAll(/^::error::Syntax error in (.+)$/gm)].map(match => match[1]).sort()};
	} finally {
		rmSync(dir, {recursive: true, force: true});
	}
}

test('files without syntax errors pass, and other files are left alone', () => {
	assert.deepEqual(lint(GOOD), {status: 0, errors: []});
});

test('one run reports every broken file, also in scripts without an extension', () => {
	assert.deepEqual(lint({...GOOD, ...BROKEN}), {status: 1, errors: Object.keys(BROKEN).sort()});
});

test('the check fails when the files cannot be listed', () => {
	assert.notEqual(lint({}).status, 0);
});

test('the required check keeps its name and runs on every PR', () => {
	assert.match(workflow, /^jobs:\n  lint:\n    runs-on: /m);
	const event = workflow.match(/^on:\n((?:  .*\n)+)/m)[1].replace(/^ *#.*\n/gm, '');
	assert.equal(event, '  pull_request:\n    types: [opened, synchronize, reopened, edited, ready_for_review]\n');
	// A skipped job counts as passed, and a name would replace "lint".
	assert.doesNotMatch(workflow, /continue-on-error|^    (if|name):/m);
	assert.match(workflow, /^ +php-version: '8\.2'$/m);
	assert.match(workflow, /^        shell: bash$/m);
});
