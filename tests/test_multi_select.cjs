// Selecting several apps, and installing, updating or deleting them together.
const assert = require('node:assert/strict');
const {test} = require('node:test');
const {load, element, plain, runTimers} = require('./page_sandbox.cjs');

const box = (type, name, more = {}) => element({checked: true, attr: {'data-type': type, 'data-name': name, 'data-deletepath': `/boot/${name}`, ...more}});
const functions = ['getSelectedApps', 'enableMultiInstall', 'clearMultiInstall', 'selectAllPrevious', 'deleteMulti', 'updateMulti', 'installMulti', 'installMultiPluginUpdatesAfterDocker', 'hidePluginPending', 'myCloseAlert'];
function open(boxes, {actionCentre = false, elements = {}} = {}) {
	const button = element({classes: actionCentre ? ['actionCenter'] : []});
	const remove = element({visible: false, classes: actionCentre ? ['actionCenter'] : []});
	return Object.assign(load(functions, {'.ca_multiselect': boxes, '.multi_installButton': [button], '.multi_deleteButton': [remove], '.multi_install': [button], ...elements}), {button, remove});
}

test('the selected apps are sorted by type', () => {
	const page = open([box('docker', 'plex'), box('plugin', 'https://x/tips.plg'), box('language', 'French', {'data-language': 'fr_FR'}), element({attr: {'data-type': 'docker', 'data-name': 'not selected'}})]);
	assert.deepEqual(plain(page.getSelectedApps()), {docker: ['plex'], plugin: ['https://x/tips.plg'], language: ['fr_FR'], deletePaths: ['/boot/plex', '/boot/https://x/tips.plg', '/boot/French']});
});
test('a selection on another page is kept, and an app is never in it twice', () => {
	const page = open([box('docker', 'plex')]);
	page.getSelectedApps();
	page.elements['.ca_multiselect'] = [box('docker', 'sonarr')];
	page.getSelectedApps();
	assert.deepEqual(plain(page.getSelectedApps().docker), ['plex', 'sonarr']);
	assert.deepEqual(JSON.parse(page.data.selected).docker, ['plex', 'sonarr']);
});
test('an app that is not selected any more is removed', () => {
	const plex = box('docker', 'plex');
	const page = open([plex, box('docker', 'sonarr'), box('plugin', 'tips')]);
	page.getSelectedApps();
	plex.checked = false;
	assert.deepEqual(plain(page.getSelectedApps()), {docker: ['sonarr'], plugin: ['tips'], language: [], deletePaths: ['/boot/sonarr', '/boot/tips']});
});
test('select all, and clear', () => {
	const boxes = [box('docker', 'a'), box('docker', 'b')];
	boxes.forEach(item => { item.checked = false; });
	const page = open(boxes);
	page.selectAllPrevious();
	assert.deepEqual(JSON.parse(page.data.selected).docker, ['a', 'b']);
	page.clearMultiInstall();
	assert.deepEqual(boxes.map(item => item.checked), [false, false]);
	assert.deepEqual(JSON.parse(page.data.selected).docker, []);
});
test('the button says how many apps it installs', () => {
	const none = open([]);
	none.enableMultiInstall();
	assert.deepEqual([none.button.value, none.button.attr.disabled, none.remove.visible], ['Install Selected Applications', true, false]);
	const one = open([box('docker', 'a')]);
	one.enableMultiInstall();
	assert.deepEqual([one.button.value, one.button.attr.disabled, one.remove.visible], ['Install 1 Selected Application', false, true]);
	const two = open([box('docker', 'a'), box('plugin', 'b')]);
	two.enableMultiInstall();
	assert.equal(two.button.value, 'Install 2 Selected Applications');
});
test('in the action centre it updates, and nothing can be deleted', () => {
	const page = open([box('docker', 'a')], {actionCentre: true});
	page.enableMultiInstall();
	assert.deepEqual([page.button.value, page.remove.visible], ['Update 1 Selected Application', false]);
});

test('delete asks first, then sends the files', () => {
	const page = open([box('docker', 'a'), box('docker', 'b')]);
	page.deleteMulti();
	assert.match(page.dialogs[0].text, />2</);
	page.dialogs[0].answer(false);
	assert.equal(page.requests.length, 0, 'Cancel deletes nothing');
	page.dialogs[0].answer(true);
	assert.deepEqual(plain(page.requests[0]), {action: 'remove_multiApplications', apps: ['/boot/a', '/boot/b']});
	assert.deepEqual(page.calls.find(call => call[0] === 'previousApps'), ['previousApps', false, true]);
});

test('install containers only', () => {
	const page = open([box('docker', 'a'), box('docker', 'b')]);
	page.installMulti();
	assert.equal(page.dialogs[0].confirmButtonText, 'Yes, install them');
	page.dialogs[0].answer(false);
	runTimers(page);
	assert.deepEqual(page.tasks, [], 'Cancel installs nothing');
	page.dialogs[0].answer(true);
	runTimers(page);
	assert.deepEqual(plain(page.tasks), [['docker', 'update_container a*b ca_docker_run_override', 'Install Applications', '', 'postMultiDockerInstall']]);
	assert.equal(page.cookies.ca_plugininstallpending, undefined);
});
test('install plugins only, in the order in which they start', () => {
	const card = element({data: {pluginurl: 'https://x/a.plg'}});
	const page = open([box('plugin', 'https://x/b-plus.plg'), box('plugin', 'https://x/b.plg'), box('plugin', 'https://x/a.plg')], {elements: {'.actionsButton': [card]}});
	page.installMulti();
	page.dialogs[0].answer(true);
	const list = 'https://x/a.plg*https://x/b.plg*https://x/b-plus.plg*';
	assert.deepEqual(plain(page.requests), [{action: 'saveMultiPluginPending', plugin: list}]);
	assert.deepEqual(plain(page.tasks), [['plugin', `multiplugin install ${list}`, 'Install Applications', '', 'reloadPage']]);
	assert.equal(card.visible, false, 'Its button is hidden while it waits');
});
test('with containers, the plugins are installed after them', () => {
	const page = open([box('docker', 'a'), box('plugin', 'https://x/p.plg')]);
	page.installMulti();
	page.dialogs[0].answer(true);
	runTimers(page);
	assert.equal(page.tasks.length, 1);
	assert.equal(page.tasks[0][0], 'docker');
	assert.equal(page.cookies.ca_plugininstallpending, 'https://x/p.plg*');
});
test('without cookies the plugins cannot follow the containers, and the user is told', () => {
	const page = open([box('docker', 'a'), box('plugin', 'https://x/p.plg')]);
	page.navigator.cookieEnabled = false;
	page.installMulti();
	assert.match(page.dialogs[0].text, /1 docker and 0 plugin/);
	assert.match(page.dialogs[0].text, /Cookies not enabled/);
});

test('update containers only', () => {
	const page = open([box('docker', 'a')]);
	page.updateMulti();
	page.dialogs[0].answer(true);
	runTimers(page);
	assert.deepEqual(plain(page.tasks), [['docker', 'update_container a', 'Update Application', '', 'actionCentre']]);
});
test('update plugins and languages together', () => {
	const page = open([box('plugin', 'https://x/p.plg'), box('language', 'French', {'data-language': 'fr_FR'})]);
	page.updateMulti();
	assert.match(page.dialogs[0].text, /2 applications/);
	page.dialogs[0].answer(true);
	assert.equal(page.tasks[0][1], 'multiplugin update https://x/p.plg*fr_FR*');
});
test('update containers, then plugins', () => {
	const page = open([box('docker', 'a'), box('plugin', 'https://x/p.plg')]);
	page.updateMulti();
	page.dialogs[0].answer(true);
	runTimers(page);
	assert.deepEqual(page.tasks.map(task => task[0]), ['docker']);
	assert.equal(page.tasks[0][4], 'installMultiPluginUpdatesAfterDocker');
	page.installMultiPluginUpdatesAfterDocker();
	runTimers(page);
	assert.equal(page.tasks[1][1], 'multiplugin update https://x/p.plg*');
	assert.equal(page.cookies.pluginVar, '', 'The list is used once');
});
