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
	return source.slice(start, end + 3).replace(/<\?=?tr\((["'])(.*?)\1\);?\?>/g, '$2');
}

/* The selection, read from the checkboxes. */
const selection = { data: { selected: '' }, boxes: [] };
selection.$ = target => typeof target === 'string'
	? { each: fn => selection.boxes.forEach(box => fn.call(box)) }
	: { attr: name => target[name], is: () => target.checked, prop: (name, value) => { target[name] = value; } };
selection.enableMultiInstall = () => {};
vm.createContext(selection);
vm.runInContext('Array.prototype.uniqueArrayElements = function() { return Array.from(new Set(this)); }; String.prototype.basename = function() { return this.split("/").pop(); };' + ['getSelectedApps', 'caSyncSelection', 'caTickSameApp', 'caDropUninstallSelection'].map(name => read(helpers, name)).join('\n'), selection);
const box = (name, type, checked, uninstall) => ({ 'data-name': name, 'data-type': type, checked, ...(uninstall ? { 'data-uninstall': 'true' } : {}) });
const select = boxes => { selection.boxes = boxes; return JSON.parse(JSON.stringify(selection.getSelectedApps())); };

let apps = select([box('web', 'docker', true), box('old', 'docker', true, true), box('a/new.plg', 'plugin', true), box('a/old.plg', 'plugin', true, true)]);
assert.deepEqual([apps.docker, apps.plugin], [['web'], ['a/new.plg']], 'only apps with an update are selected for the update');
assert.deepEqual([apps.uninstallDocker, apps.uninstallPlugin], [['old'], ['a/old.plg']], 'only apps without an update are selected for the uninstall');
apps = select([]);
assert.deepEqual(apps.uninstallDocker, ['old'], 'an app whose card is not loaded stays selected');
apps = select([box('old', 'docker', false, true)]);
assert.deepEqual(apps.uninstallDocker, [], 'clearing a checkbox takes the app off the uninstall list');

/* Installed Apps: All, Docker and Plugins each show a part of the same selection. */
selection.data.selected = '';
const named = (name, type, checked, title) => ({ ...box(name, type, checked, true), 'data-humanName': title });
select([named('old', 'docker', true, 'old'), named('a/old.plg', 'plugin', false, 'Old Plugin'), { ...named('nl_NL', 'language', true, 'Dutch'), 'data-language': undefined }]);
apps = select([named('a/old.plg', 'plugin', true, 'Old Plugin')]);
assert.deepEqual([apps.uninstallDocker, apps.uninstallPlugin, apps.uninstallLanguage], [['old'], ['a/old.plg'], ['nl_NL']], 'apps ticked in another section stay selected');
assert.deepEqual(apps.uninstallNames, { 'docker:old': 'old', 'language:nl_NL': 'Dutch', 'plugin:a/old.plg': 'Old Plugin' }, 'the names of apps without a card on the page are kept');
assert.deepEqual([apps.docker, apps.plugin, apps.language, apps.deletePaths], [[], [], [], []], 'an uninstall tick selects nothing to install or update');

/* A card that scrolls back into view has the tick of when the server drew it. */
const returned = [named('old', 'docker', false, 'old'), named('kept', 'docker', true, 'kept'), named('a/old.plg', 'plugin', false, 'Old Plugin'), named('nl_NL', 'language', false, 'Dutch')];
selection.boxes = returned;
selection.caSyncSelection();
assert.deepEqual(returned.map(item => item.checked), [true, false, true, true], 'a card that comes back shows the selection of now, not the tick it was drawn with');
assert.deepEqual(select(returned).uninstallDocker, ['old'], 'an app that was unticked is not selected again by scrolling');

selection.caDropUninstallSelection('plugin', ['old.plg']);
assert.equal(returned[2].checked, false, 'a plugin whose uninstall starts is unticked');
apps = select(returned);
assert.deepEqual([apps.uninstallDocker, apps.uninstallPlugin, apps.uninstallLanguage], [['old'], [], ['nl_NL']], 'the other apps stay selected when one is uninstalled');
selection.data.selected = '';
selection.caSyncSelection();
assert.deepEqual(returned.map(item => item.checked), [false, false, false, false], 'with nothing selected no card is ticked');

const updates = [box('web', 'docker', false), { ...box('Dutch', 'language', false), 'data-language': 'nl_NL' }, box('web', 'docker', true, true)];
selection.data.selected = JSON.stringify({ docker: ['web'], language: ['nl_NL'] });
selection.boxes = updates;
selection.caSyncSelection();
assert.deepEqual(updates.map(item => item.checked), [true, true, false], 'a tick for an update never becomes a tick for an uninstall');

/* Two saved templates with one name are two cards. In Previous Apps each is its own app. */
const template = (file, checked) => ({ ...box('plex', 'docker', checked), 'data-deletepath': file });
for (const ticked of [0, 1]) {
	const cards = ['my-plex.xml', 'plex.xml'].map((file, index) => template(file, index === ticked));
	selection.data.selected = '';
	select(cards);
	selection.caSyncSelection();
	assert.deepEqual(cards.map(item => item.checked), [ticked === 0, ticked === 1], `ticking saved template ${ticked + 1} of two with one name ticks only that one`);
	assert.deepEqual(select(cards).deletePaths, [cards[ticked]['data-deletepath']], 'only the ticked template would be removed');
}
/* In Installed Apps both are the same container. */
const twins = [box('plex', 'docker', true, true), box('plex', 'docker', false, true), box('other', 'docker', false, true), box('plex', 'plugin', false, true)];
selection.data.selected = '';
selection.boxes = twins;
selection.caTickSameApp(twins[0]);
assert.deepEqual(twins.map(item => item.checked), [true, true, false, false], 'ticking one card of a container ticks its other card, and no other app');
assert.deepEqual(select(twins).uninstallDocker, ['plex'], 'a container with two cards is selected once');
twins[0].checked = false;
selection.caTickSameApp(twins[0]);
assert.deepEqual(select(twins).uninstallDocker, [], 'unticking one card of a container takes the container off the list');

/* The bulk uninstall. */
const source = ['uninstallMulti', 'caUninstallDockerCommand', 'multiUninstallPlugins', 'caUninstallPlugins'].map(name => read(page, name)).join('\n');
function run(uninstallDocker, uninstallPlugin, { confirm = true, busy = false, answered = true, missing = null, tasks, uninstallLanguage = [] } = {}) {
	const events = [];
	const timers = [];
	const dialogs = [];
	const dropped = [];
	const context = {
		getSelectedApps: () => ({ docker: ['web'], plugin: ['a/new.plg'], language: [], uninstallDocker, uninstallPlugin, uninstallLanguage,
			uninstallNames: { 'docker:old.plg': 'Container card', 'plugin:a/old.plg': 'Old <Plugin>', 'language:nl_NL': 'Dutch' } }),
		caDropUninstallSelection(type, names) { dropped.push([type, names.join()]); },
		/* Resolves only for requests that were really passed in, like jQuery. */
		$: Object.assign(() => ({}), {
			when(...requests) {
				const ready = requests.length === uninstallPlugin.length + uninstallLanguage.length && requests.every(request => request && request.sent);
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
	const atConfirm = dropped.length;
	const flush = () => { while (timers.length) timers.shift()(); };
	flush();
	/* Unraid before 7.4 calls the callback by evaluating its name with the value in double quotes. */
	const finish = () => { events.length = 0; dialogs.length = 0; vm.runInContext(`multiUninstallPlugins("${context.batch}")`, context); flush(); return events; };
	return { events, dialogs, dropped, atConfirm, finish };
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

assert.deepEqual(mixed.dropped, [['docker', 'old,older'], ['plugin', 'old.plg,gone.plg'], ['language', 'old.plg,gone.plg']], 'every app of the batch is unticked as soon as it is confirmed');
assert.equal(mixed.atConfirm, 3, 'nothing of the batch still looks selected while its containers are uninstalled');
const pack = run([], ['a/old.plg'], { uninstallLanguage: ['nl_NL'] });
assert.deepEqual(pack.events, [['plugin', 'multiplugin remove old.plg*nl_NL', 'Uninstall Plugins', 'postUninstallPlugin']], 'a language pack is removed by its code, together with the plugins');
assert.ok(pack.dialogs[0].text.includes('Dutch'), 'the question names the language pack');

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
assert.deepEqual(run(['old'], ['a/old.plg'], { confirm: false }).dropped, [], 'cancelling keeps the selection');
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
function buttons(selected, selectionView = 'action') {
	const state = {};
	const context = {
		data: { selectionView },
		getSelectedApps: () => ({ docker: [], plugin: [], language: [], uninstallDocker: [], uninstallPlugin: [], uninstallLanguage: [], ...selected }),
		tr: text => text,
		sprintf: (text, value) => text.replace('%s', value),
		$: selector => {
			const set = values => { for (const name of selector.split(',')) state[name] = { ...state[name], ...values }; return element; };
			const element = {
				hasClass: () => true, hide: () => set({ visible: false }), show: () => set({ visible: true }),
				attr: (name, value) => set({ [name]: value }), val: value => set({ value }), toggle: visible => set({ visible }),
			};
			return element;
		},
	};
	vm.runInNewContext(`${read(page, 'enableMultiInstall')}; enableMultiInstall();`, context);
	return { update: state['.multi_installButton'].value, updateOff: (state['.multi_install'] || {}).disabled, clearOff: state['.multi_installClear'].disabled,
		uninstall: { visible: state['.multi_uninstallButton'].visible, value: state['.multi_uninstallButton'].value }, uninstallOff: state['.multi_uninstallButton'].disabled, updateShown: state['.multi_installButton'].visible };
}
assert.deepEqual(buttons({ docker: ['web'], uninstallDocker: ['old'], uninstallPlugin: ['a/old.plg'] }),
	{ update: 'Update 1', updateOff: false, clearOff: false, uninstall: { visible: true, value: 'Uninstall 2' }, uninstallOff: false, updateShown: true }, 'both buttons count their own apps');
assert.deepEqual(buttons({ uninstallDocker: ['old'] }),
	{ update: 'Update', updateOff: true, clearOff: false, uninstall: { visible: true, value: 'Uninstall 1' }, uninstallOff: false, updateShown: true }, 'without an app to update only the uninstall is available');
const updateOnly = buttons({ docker: ['web'] });
assert.deepEqual([updateOnly.update, updateOnly.uninstall.visible], ['Update 1 Selected Application', false], 'without an app to uninstall the bar is as before');
const nothing = buttons({});
assert.deepEqual([nothing.updateOff, nothing.clearOff, nothing.uninstall.visible], [true, true, false], 'with nothing selected no button is available');

for (const [selected, value, off] of [[{}, 'Uninstall Selected Applications', true], [{ uninstallLanguage: ['nl_NL'] }, 'Uninstall 1 Selected Application', false],
	[{ uninstallDocker: ['old'], uninstallPlugin: ['a/old.plg'] }, 'Uninstall 2 Selected Applications', false]]) {
	const bar = buttons(selected, 'installed');
	assert.deepEqual([bar.uninstall, bar.uninstallOff, bar.clearOff, bar.updateShown], [{ visible: true, value }, off, off, false], `Installed Apps only offers "${value}"`);
}

/* Which selection is kept when another list is opened. */
const shown = [];
const list = { data: {}, cleared: 0, getMaxPerPage: () => 12, post(options, callback) { callback({}); }, clearMultiInstall() { list.cleared++; }, enableMultiInstall() {}, changeSortOrder() {},
	$: selector => ({ show() { shown.push(selector); }, addClass() {}, removeClass() {} }) };
vm.createContext(list);
vm.runInContext(read(page, 'getPrevApps'), list);
const open = (installed, dontClear) => { list.cleared = 0; list.getPrevApps(installed, '', dontClear); return list.cleared > 0; };
open(true, true);
assert.deepEqual(shown, ['.multi_installDiv'], 'the buttons are shown under Installed Apps');
assert.equal(open(true, true), false, 'the selection is kept between All, Docker and Plugins of Installed Apps');
assert.equal(open(false, true), true, 'Previous Apps does not take over the selection of Installed Apps');
assert.equal(open(false, true), false, 'the selection is kept between All, Docker and Plugins of Previous Apps');
assert.equal(open(true, true), true, 'Installed Apps does not take over the selection of Previous Apps');
assert.equal(open('action'), true, 'the Action Centre starts without a selection');
assert.equal(open(true, true), true, 'Installed Apps does not take over the selection of the Action Centre');
for (const [category, filter] of [['installed_apps', ''], ['inst_docker', ', "docker"'], ['inst_plugins', ', "plugins"']])
	assert.ok(clicks.includes(`case "${category}": previousApps(true, true${filter}); break;`), `opening ${category} keeps the selection`);
assert.ok(clicks.includes('".ca_multiselect", function() { caTickSameApp(this); enableMultiInstall(); });'), 'a click on a checkbox updates the other card of the same app before the count');

/* Everything that is not under test answers with itself. */
const any = new Proxy(function() {}, { get: (target, key) => key === 'length' ? 0 : key === Symbol.toPrimitive ? () => '' : any, apply: () => any });
function load(names, context) {
	const source = names.map(name => read(page, name)).join('\n');
	const known = { data: {}, setTimeout() {}, $: any, ...context };
	for (const word of source.match(/\b[a-zA-Z_]\w*\b/g))
		if (!(word in known) && !(word in globalThis) && !names.includes(word)) known[word] = any;
	vm.createContext(known);
	vm.runInContext('String.prototype.basename = function() { return this.split("/").pop(); };' + source, known);
	return known;
}

/* A restored page knows which list it shows, before the first click. */
for (const [category, view] of [['installed_apps', 'installed'], ['inst_docker', 'installed'], ['inst_plugins', 'installed'], ['previous_apps', 'previous'],
	['prev_docker', 'previous'], ['prev_plugins', 'previous'], ['action_centre', 'action'], ['Backup', '']]) {
	const bars = [];
	const known = load(['caSelectionView', 'getCategories'], { restoreStateMenu: category, restoreStateHomeSection: '', post: (options, callback) => { if (options.action !== 'getCategoriesPresent') callback({}); },
		enableMultiInstall() { bars.push(known.data.selectionView); } });
	known.getCategories();
	assert.deepEqual(bars, [view], `a page restored on ${category} sets its buttons for ${view || 'no list'}`);
}

/* One app that is uninstalled from its card leaves the selection. */
for (const [name, argument, expected] of [['uninstallApp', '/var/log/plugins/old.plg', ['plugin', 'old.plg']], ['removeLanguage', 'nl_NL', ['language', 'nl_NL']]]) {
	for (const confirm of name === 'uninstallApp' ? [true, false] : [true]) {
		const dropped = [];
		load([name], { post: (options, callback) => callback({}), swal: (options, callback) => callback(confirm), caDropUninstallSelection: (type, names) => dropped.push([type, names.join()]) })[name](argument, 'Old');
		assert.deepEqual(dropped, confirm ? [expected] : [], `${name} ${confirm ? 'unticks only that app' : 'keeps the selection when it is cancelled'}`);
	}
}

/* Cards that are drawn again take their ticks from the selection after they are on the page. */
function drawn(name, cache, argument) {
	const order = [];
	const node = top => ({ getBoundingClientRect: () => ({ top, bottom: top + 100, height: 100 }), parentNode: { removeChild() {} } });
	const cards = [node(0), node(100), node(200)];
	const area = { scrollTop: 0, clientHeight: 1000, getBoundingClientRect: () => ({ top: 0 }) };
	const known = load([name], { data: { nextpage: 0 }, caCardCache: cache, getComputedStyle: () => ({}), caVirtCardsPerRow: () => 1, caVirtRowHeight: () => 100, caVirtSpacerHeight: () => 300,
		caVirtSpacer: () => ({ after: html => order.push(html) }), caVirtBottomSpacer: () => ({ before: html => order.push(html) }), caRenderStructuredFresh: content => order.push(content.cards.join('')),
		caSyncSelection: () => order.push('sync'),
		$: Object.assign(selector => selector === '.mainArea' ? [area] : selector === '#templates_content .ca_templatesDisplay'
			? { length: 1, find: () => cards, first: () => ({ length: 1, append: html => order.push(html) }) } : any, { isArray: Array.isArray }) });
	known[name](...argument);
	return order;
}
assert.deepEqual(drawn('updateDisplay', { cache: [] }, [{ cards: ['a', 'b'] }]), ['ab', 'sync'], 'a new list gets the ticks of the selection');
assert.deepEqual(drawn('updateDisplay', { cache: ['a'] }, [{ cards: ['b'] }, true]), ['b', 'sync'], 'a page that is added gets the ticks of the selection');
assert.deepEqual(drawn('caVirtUpdate', { cache: ['a', 'b', 'c', 'd', 'e', 'f'], firstInDom: 3, lastInDom: 5 }, []), ['abc', 'sync'], 'cards that scroll back in at the top get the ticks of the selection');
assert.deepEqual(drawn('caVirtUpdate', { cache: ['a', 'b', 'c', 'd', 'e', 'f'], firstInDom: 0, lastInDom: 2 }, []), ['def', 'sync'], 'cards that scroll back in at the bottom get the ticks of the selection');

console.log('Bulk uninstall tests passed');
