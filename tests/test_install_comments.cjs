// Run with: node tests/test_install_comments.cjs
const { assert } = require('./chatty.cjs');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const page = fs.readFileSync(path.join(__dirname,
	'../source/community.applications/usr/local/emhttp/plugins/community.applications/Apps.page'), 'utf8');
const block = name => {
	const match = page.match(new RegExp(`function ${name}\\([\\s\\S]*?\\n\\}\\n`));
	assert.ok(match, name + ' exists');
	return match[0].replace(/<\?[\s\S]*?\?>/g, 'translation');
};

// The doubles stand in for the jQuery calls only, not for a real DOM.
function run(comments, answer) {
	const events = [];
	let delayed;
	const context = {
		$: selector => {
			// The sidebar may already show something else, so the comments must not be read from the page.
			assert.equal(selector, '<div>', 'the comments are cleaned in a new element, not in the page');
			let content;
			const element = {
				find: () => ({ each() {} }),
				text: () => content.replace(/<[^>]*>/g, ''),
				html(value) { if (value === undefined) return content; content = value; return element; },
			};
			return element;
		},
		swal(options, callback) { events.push(['dialog', options.text]); callback(answer); },
		setTimeout(callback, delay) { assert.ok(delay >= 300, 'wait until the dialog has closed'); delayed = callback; },
	};
	context.$.trim = value => value.trim();
	context.$.map = (list, callback) => list.map(value => callback(value)).filter(value => value !== null);
	vm.runInNewContext(block('caConfirmComments'), context);
	context.caConfirmComments(comments, () => events.push(['install']));
	if (delayed) {
		assert.equal(events.length, 1, 'no install while the dialog closes');
		delayed();
	}
	return events;
}

assert.deepEqual(run([], true), [['install']], 'no comment installs at once');
assert.deepEqual(run([' <br>'], true), [['install']], 'a blank comment installs at once');
assert.deepEqual(run(['<br>Deprecated', 'Privileged'], true), [['dialog', 'Deprecated<br><br>Privileged'], ['install']], 'OK installs');
assert.deepEqual(run(['Deprecated'], false), [['dialog', 'Deprecated']], 'Cancel does not install');

// The install starts from a timer, where there is no click event.
for (const [name, args] of [['displayTags', [5, false]], ['popupInstallXML', ['/a.xml', 'default']]]) {
	const calls = [];
	const context = { saveState() {}, post: () => calls.push(name), installXML: () => calls.push(name) };
	context.window = context;
	vm.runInNewContext(block(name), context);
	context[name](...args);
	assert.deepEqual(calls, [name], name + ' runs without a click event');
}

console.log('PASS: Comments are confirmed before an install from the app panel');
