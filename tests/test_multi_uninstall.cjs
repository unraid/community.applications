// Run with: node tests/test_multi_uninstall.cjs
const { assert } = require('./chatty.cjs');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const root = path.join(__dirname, '../source/community.applications/usr/local/emhttp/plugins/community.applications');
const page = fs.readFileSync(path.join(root, 'Apps.page'), 'utf8');
const helpers = fs.readFileSync(path.join(root, 'javascript/helpers.js'), 'utf8');

/** A function that starts in column zero, with its PHP translation tags replaced by their text. */
function read(source, name) {
	const start = source.indexOf(`function ${name}(`);
	const end = source.indexOf('\n}\n', start);
	assert.ok(start >= 0 && end > start, `${name} is found`);
	return source.slice(start, end + 3).replace(/<\?tr\((["'])(.*?)\1\);?\?>/g, '$2');
}

/* The selection, read from the checkboxes. */
const selection = { data: { selected: '' }, boxes: [] };
selection.$ = target => typeof target === 'string'
	? { each: fn => selection.boxes.forEach(box => fn.call(box)) }
	: { attr: name => target[name], is: () => target.checked };
vm.createContext(selection);
vm.runInContext('Array.prototype.uniqueArrayElements = function() { return Array.from(new Set(this)); };' + read(helpers, 'getSelectedApps'), selection);
const box = (name, type, checked, uninstall) => ({ 'data-name': name, 'data-type': type, checked, ...(uninstall ? { 'data-uninstall': 'true' } : {}) });
const select = boxes => { selection.boxes = boxes; return JSON.parse(JSON.stringify(selection.getSelectedApps())); };

let apps = select([box('web', 'docker', true), box('old', 'docker', true, true), box('a/new.plg', 'plugin', true), box('a/old.plg', 'plugin', true, true)]);
assert.deepEqual([apps.docker, apps.plugin], [['web'], ['a/new.plg']], 'only apps with an update are selected for the update');
assert.deepEqual([apps.uninstallDocker, apps.uninstallPlugin], [['old'], ['a/old.plg']], 'only apps without an update are selected for the uninstall');
apps = select([]);
assert.deepEqual(apps.uninstallDocker, ['old'], 'an app whose card is not loaded stays selected');
apps = select([box('old', 'docker', false, true)]);
assert.deepEqual(apps.uninstallDocker, [], 'clearing a checkbox takes the app off the uninstall list');

/* The bulk uninstall. */
const source = ['uninstallMulti', 'caUninstallDockerCommand', 'multiUninstallPlugins', 'caUninstallPlugins'].map(name => read(page, name)).join('\n');
function run(uninstallDocker, uninstallPlugin, { confirm = true, busy = false, answered = true, missing = null, tasks } = {}) {
	const events = [];
	const timers = [];
	const dialogs = [];
	const context = {
		getSelectedApps: () => ({ docker: ['web'], plugin: ['a/new.plg'], language: [], uninstallDocker, uninstallPlugin }),
		/* Resolves only for requests that were really passed in, like jQuery. */
		$: Object.assign(target => typeof target === 'string'
			? { each: fn => [
				{ 'data-type': 'docker', 'data-name': 'old.plg', 'data-humanName': 'Container card' },
				{ 'data-type': 'plugin', 'data-name': 'a/old.plg', 'data-humanName': 'Old <Plugin>' },
			].forEach(item => fn.call(item)) }
			: { attr: name => target[name] }, {
			when(...requests) {
				const ready = requests.length === uninstallPlugin.length && requests.every(request => request && request.sent);
				return { fail() { return this; }, done(fn) { if (ready) fn(); return this; } };
			},
		}),
		post(options, callback) {
			if (options.action === 'checkPluginInProgress') { if (answered) callback({ inProgress: busy }); }
			else if (missing === 'fails') return { fail(fn) { fn(); } };
			else { events.push(['post', options.action, JSON.parse(options.apps).docker.join()]); callback({ missing: missing || uninstallDocker }); }
			return { sent: true, fail() {} };
		},
		swal(options, callback) { dialogs.push(options); if (callback) callback(confirm); },
		caHtmlText: text => String(text).replace(/</g, '&lt;'),
		disableSearch() {}, enableSearch() { events.push('enableSearch'); }, myCloseAlert() {}, overrideSweetAlertConfirm() {}, restoreSweetAlertConfirm() {},
		ca_openDocker(command, title, batch, callback) { events.push(['docker', command, title, callback]); context.batch = batch; },
		ca_openPlugin(command, title, unused, callback) { events.push(['plugin', command, title, callback]); },
		postUninstallDocker() { events.push('postUninstallDocker'); },
		setTimeout(fn) { timers.push(fn); },
	};
	if (tasks) context.taskList = tasks;
	vm.createContext(context);
	vm.runInContext('String.prototype.basename = function() { return this.split("/").pop(); };' + source, context);
	context.uninstallMulti();
	const flush = () => { while (timers.length) timers.shift()(); };
	flush();
	/* Unraid before 7.4 calls the callback by evaluating its name with the value in double quotes. */
	const finish = () => { events.length = 0; dialogs.length = 0; vm.runInContext(`multiUninstallPlugins("${context.batch}")`, context); flush(); return events; };
	return { events, dialogs, finish };
}

const both = [['old', 'older'], ['a/old.plg', 'b/gone.plg']];
const command = 'uninstallDocker.php old older nchan';
const mixed = run(...both);
assert.deepEqual(mixed.events, [['docker', command, 'Uninstall Applications', 'multiUninstallPlugins']], 'the containers are uninstalled first, without the apps selected for an update');
for (const name of ['old', 'older', 'Old &lt;Plugin>', 'gone.plg']) assert.ok(mixed.dialogs[0].text.includes(name), `the question names ${name}`);
const sameName = run(['old.plg'], ['a/old.plg']).dialogs[0].text;
assert.ok(sameName.includes('Container card') && sameName.includes('Old &lt;Plugin>'), 'a container and a plugin file with the same name keep their own names');
assert.ok(!mixed.dialogs[0].text.includes('web'), 'the question does not name an app that gets an update');
const removePlugins = ['plugin', 'multiplugin remove old.plg*gone.plg', 'Uninstall Plugins', 'postUninstallPlugin'];
assert.deepEqual(mixed.finish(), [['post', 'verifyMultiInstall', 'old,older'], removePlugins], 'the plugins follow once Docker says that the containers are gone');

const left = run(...both, { missing: ['old'] });
assert.deepEqual(left.finish(), [['post', 'verifyMultiInstall', 'old,older'], 'postUninstallDocker'], 'the plugins stay when a container is still there');
assert.equal(left.dialogs[0].title, 'Plugins not uninstalled', 'the user is told that the plugins stay');
assert.deepEqual(run(...both, { missing: 'fails' }).finish(), ['postUninstallDocker'], 'the plugins stay when Docker cannot be asked');
assert.deepEqual(run(...both, { tasks: [{ cmd: command, status: 'error', abort_requested: 6, created: 5 }] }).finish(), ['postUninstallDocker'], 'the plugins stay when the container task was stopped');
assert.deepEqual(run(...both, { tasks: [{ cmd: command, status: 'done', created: 9 }, { cmd: command, status: 'error', abort_requested: 6, created: 5 }] }).finish().at(-1), removePlugins, 'an earlier stopped task does not stop a new one');
assert.deepEqual(run(...both, { tasks: [{ cmd: command, status: 'error', created: 5 }] }).finish().at(-1), removePlugins, 'the plugins follow when only an image could not be removed');

assert.deepEqual(run([], ['a/old.plg']).events, [['plugin', 'multiplugin remove old.plg', 'Uninstall Plugin', 'postUninstallPlugin']], 'plugins alone need no container task');
assert.deepEqual(run(['old'], []).finish(), ['postUninstallDocker'], 'containers alone refresh the list when they are gone');

assert.deepEqual(run(['old'], ['a/old.plg'], { confirm: false }).events, ['enableSearch'], 'cancelling uninstalls nothing');
assert.deepEqual(run([], ['a/old.plg'], { busy: true }).events, ['enableSearch'], 'a plugin that is being installed is not uninstalled');
const unanswered = run([], ['a/old.plg'], { answered: false });
assert.deepEqual([unanswered.events, unanswered.dialogs], [['enableSearch'], []], 'nothing is asked when the server did not check the plugin');
assert.deepEqual(run(['old; reboot'], []).events, [], 'a name that is not a container name never reaches the command');
assert.deepEqual(run([], []).dialogs, [], 'nothing selected asks nothing');

const clicks = fs.readFileSync(path.join(root, 'javascript/clickHandlers.js'), 'utf8');
assert.ok(/\$\("\.multi_uninstallButton"\)\.click\(function\(\) \{ uninstallMulti\(\); \}\)/.test(clicks), 'the button starts the bulk uninstall');
const html = fs.readFileSync(path.join(root, 'skins/Narrow/skin.html'), 'utf8');
const gated = html.slice(html.indexOf("<div class='multi_installDiv'>")).match(/\$firstRun !== "true"[\s\S]*?endif/)[0];
assert.ok(gated.includes("class='multi_uninstallButton'"), 'the button is not there before the disclaimer is accepted');

/* The buttons under the cards. */
function buttons(selected) {
	const state = {};
	const context = {
		getSelectedApps: () => ({ docker: [], plugin: [], language: [], uninstallDocker: [], uninstallPlugin: [], ...selected }),
		tr: text => text,
		sprintf: (text, value) => text.replace('%s', value),
		$: selector => {
			const set = values => { for (const name of selector.split(',')) state[name] = { ...state[name], ...values }; return element; };
			const element = {
				hasClass: () => true, hide: () => element, show: () => element,
				attr: (name, value) => set({ [name]: value }), val: value => set({ value }), toggle: visible => set({ visible }),
			};
			return element;
		},
	};
	vm.runInNewContext(`${read(page, 'enableMultiInstall')}; enableMultiInstall();`, context);
	return { update: state['.multi_installButton'].value, updateOff: state['.multi_install'].disabled, clearOff: state['.multi_installClear'].disabled, uninstall: state['.multi_uninstallButton'] };
}
assert.deepEqual(buttons({ docker: ['web'], uninstallDocker: ['old'], uninstallPlugin: ['a/old.plg'] }),
	{ update: 'Update 1', updateOff: false, clearOff: false, uninstall: { visible: true, value: 'Uninstall 2' } }, 'both buttons count their own apps');
assert.deepEqual(buttons({ uninstallDocker: ['old'] }),
	{ update: 'Update', updateOff: true, clearOff: false, uninstall: { visible: true, value: 'Uninstall 1' } }, 'without an app to update only the uninstall is available');
const updateOnly = buttons({ docker: ['web'] });
assert.deepEqual([updateOnly.update, updateOnly.uninstall.visible], ['Update 1 Selected Application', false], 'without an app to uninstall the bar is as before');
const nothing = buttons({});
assert.deepEqual([nothing.updateOff, nothing.clearOff, nothing.uninstall.visible], [true, true, false], 'with nothing selected no button is available');

console.log('Bulk uninstall tests passed');
