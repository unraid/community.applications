// The file check runs when the Info panel opens, not on every page load.
// Run with: node tests/test_modified_code.cjs
const { assert } = require('./chatty.cjs');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const root = path.join(__dirname, '../source/community.applications/usr/local/emhttp/plugins/community.applications');
const page = fs.readFileSync(path.join(root, 'Apps.page'), 'utf8');
const skin = fs.readFileSync(path.join(root, 'skins/Narrow/skin.html'), 'utf8');
const exec = fs.readFileSync(path.join(root, 'include/exec.php'), 'utf8');
const scripts = fs.readdirSync(path.join(root, 'javascript')).filter(name => name.endsWith('.js'))
	.map(name => fs.readFileSync(path.join(root, 'javascript', name), 'utf8')).join('\n');

assert.doesNotMatch(page, /md5sum/, 'loading Apps does not check the files');
assert.doesNotMatch(skin, /md5sum|md5Error/, 'the skin does not check the files or use the result of the old check');
assert.equal(((page + scripts).match(/caRefreshModifiedCode\(/g) || []).length, 2, 'only showCredits starts the check');
assert.equal(((page + scripts).match(/checkModifiedCode/g) || []).length, 1, 'the check is requested in one place');
assert.match(exec, /case 'checkModifiedCode':\s*checkModifiedCode\(\);/, 'the action runs the check');
assert.equal((skin.match(/<span class='modifiedCode ca_hide'>Modified Code<\/span>/g) || []).length, 1, 'the Modified Code label starts hidden');

const code = ['showCredits', 'caRefreshModifiedCode'].map(name => page.match(new RegExp(`^function ${name}\\([^]*?^}`, 'm'))[0]).join('\n');

/** Open Info with a server that sends this answer, or no answer when the request fails. */
function openInfo(answer) {
	const steps = [];
	let hidden = 'unchanged';
	vm.runInNewContext(code + '\nshowCredits();', {
		window: {}, execURL: 'exec.php', data: {tabId: 'tab1'},
		post() { assert.fail('post would close the panel when the request fails'); },
		postNoSpin() { assert.fail('postNoSpin would close the panel when the request fails'); },
		$: Object.assign(selector => ({
			showAlternateView() { steps.push('open ' + selector); },
			toggleClass(name, value) {
				assert.equal(selector + ' ' + name, '.ca_creditVersion .modifiedCode ca_hide', 'the label in the stored and the open panel is switched');
				hidden = value;
			},
		}), {
			post(url, options) {
				steps.push(`${url} ${options.action} ${options.tabId}`);
				assert.ok(!('caFeedCheck' in options), 'the request does not ask whether another tab updated the feed');
				return {done(callback) { if (answer !== undefined) callback(answer); }};
			},
		}),
	});
	assert.deepEqual(steps, ['open #caCredits', 'exec.php checkModifiedCode tab1'], 'the panel opens before the files are checked');
	return hidden;
}
assert.equal(openInfo({modified: true}), false, 'the label is shown when a file is modified');
assert.equal(openInfo({modified: false}), true, 'the label is hidden when no file is modified');
assert.equal(openInfo(undefined), 'unchanged', 'a failed request leaves the panel and the label alone');
console.log('PASS: Modified Code is checked when the Info panel opens');
