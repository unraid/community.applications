// Run with: node tests/test_clear_tasks_button.cjs
// The button on the Statistics view that clears stuck tasks and pending plugins.
const { assert } = require('./chatty.cjs');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const root = path.join(__dirname, '../source/community.applications/usr/local/emhttp/plugins/community.applications');
const handler = fs.readFileSync(path.join(root, 'javascript/clickHandlers.js'), 'utf8').match(/^\t\$\("body"\)\.on\("click", "\.caClearTasks"[^]*?^\t\}\);/m);
assert.ok(handler, 'the button has a click handler');
const buttons = fs.readFileSync(path.join(root, 'skins/Narrow/skin.html'), 'utf8').match(/caButton (caClearCache|caTroubleshooting|caClearTasks)[^']*/g);
assert.deepEqual(buttons, ['caButton caClearCache', 'caButton caTroubleshooting', 'caButton caClearTasks ca_hide'], 'only the button that clears tasks is hidden at first');
const opener = fs.readFileSync(path.join(root, 'javascript/clickHandlers.js'), 'utf8').match(/^\t\$\("body"\)\.on\("click", "\.caTroubleshooting"[^]*?^\t\}\);/m);
let toggled;
vm.runInNewContext(opener[0], {$: selector => ({
	on(event, target, fn) { fn.call('button'); },
	closest: view => ({find: buttons => ({toggleClass(name) { toggled = [selector + ' ' + view, buttons, name]; }})}),
})});
assert.deepEqual([...toggled], ['button .ca_statistics', '.caClearTasks', 'ca_hide'], 'the Troubleshooting button shows it only in its own view, and hides it again');

function click({taskSystem = true, confirm = true, answer = {left: 0}} = {}) {
	const log = {posts: [], banner: null, spinner: 0};
	let onClick;
	const $ = () => ({on(event, selector, fn) { onClick = fn; }});
	$.post = url => {
		log.posts.push(url);
		const chain = {done(fn) { if (answer) fn(answer); return chain; }, fail(fn) { if (!answer) fn(); return chain; }, always(fn) { fn(); return chain; }};
		return chain;
	};
	vm.runInNewContext(handler[0], {
		$, tr: text => text, caHasTaskSystem: () => taskSystem, mySpinner() { log.spinner++; }, myCloseSpinner() { log.spinner--; },
		caShowTransientBanner(text) { log.banner = text; },
		swal(options, callback) { log.question = options; log.before = log.posts.length; callback(confirm); },
	});
	onClick();
	return log;
}

const done = click();
assert.ok(done.question.showCancelButton && done.before === 0, 'nothing is cleared before the user confirms');
assert.ok(done.question.text.includes('every task on the server') && done.question.text.includes('cut off'), 'the question says that running tasks are stopped');
assert.deepEqual(done.posts, ['/plugins/community.applications/include/clear_tasks.php'], 'confirming clears everything once');
assert.equal(done.banner, 'Stuck tasks and pending plugins have been cleared', 'the user is told that it worked');
assert.equal(done.spinner, 0, 'the spinner is gone afterwards');
assert.deepEqual(click({confirm: false}).posts, [], 'canceling clears nothing');
assert.ok(!click({taskSystem: false}).question.text.includes('task'), 'before Unraid 7.4 the question is only about pending plugins');
assert.equal(click({answer: {left: 1}}).banner, 'Some tasks could not be stopped', 'a task that cannot be stopped is mentioned');
const failed = click({answer: null});
assert.deepEqual([failed.banner, failed.spinner], ['The stuck tasks could not be cleared', 0], 'a failed request is mentioned');
console.log('PASS: stuck tasks are only cleared after a question');
