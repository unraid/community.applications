// Run with: node tests/test_create_network_popup.cjs
// The AddContainer popup creates a missing Docker network only after the user agrees.
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const page = fs.readFileSync(path.join(__dirname,
	'../source/community.applications/usr/local/emhttp/plugins/community.applications/ca_browser_back_helper.page'), 'utf8');
const script = page.match(/<script>([^]*?)<\/script>/)[1];
const offer = {
	network: 'proxynet', xml: '/tmp/app.xml', type: 'second', confirm: 'Create network', cancel: 'No',
	failedTitle: 'Network not created', failedText: 'failed', updateTitle: 'Network created', updateText: 'update failed',
};

function run(note, replies = {}) {
	const store = {ca_port_adjustments: JSON.stringify(note)};
	const state = {posts: [], dialogs: [], loads: [], store};
	const $ = arg => typeof arg === 'function' ? arg() : {is: () => false};
	$.post = (url, data) => {
		if (data.action !== 'dropInfoCache') state.posts.push(data);
		const reply = replies[data.action];
		const request = {
			done(callback) { if (reply !== 'fail') callback(reply); return request; },
			fail(callback) { if (reply === 'fail') callback(); return request; },
		};
		return request;
	};
	const context = {
		$, JSON, setTimeout: callback => callback(),
		sessionStorage: {
			getItem: key => store[key] ?? null,
			setItem: (key, value) => { store[key] = value; },
			removeItem: key => { delete store[key]; },
		},
		swal: (options, callback) => state.dialogs.push({options, callback}),
		location: {pathname: '/Apps/AddContainer', search: '?xmlTemplate=default:/tmp/app.xml', replace: url => state.loads.push(url)},
	};
	context.window = context;
	vm.runInNewContext(script, context);
	assert.equal(state.dialogs.length, 1);
	return state;
}

let state = run({title: 'Ports', text: 'text'});
assert.equal(state.dialogs[0].options.showCancelButton, false);
assert.equal(state.dialogs[0].options.closeOnConfirm, true);
state.dialogs[0].callback(true);
assert.deepEqual(state.posts, [], 'a plain notice does nothing');

const note = {title: 'Network changed', text: 'text', createNetwork: offer};
state = run(note);
assert.equal(state.dialogs[0].options.confirmButtonText, 'Create network');
assert.equal(state.dialogs[0].options.cancelButtonText, 'No');
assert.equal(state.dialogs[0].options.closeOnConfirm, false);
assert.deepEqual(state.posts, [], 'nothing is created before the user agrees');
state.dialogs[0].callback(false);
assert.deepEqual(state.posts, [], 'No creates nothing');

const plain = value => JSON.parse(JSON.stringify(value));
state = run(note, {createDockerNetwork: {status: 'ok'}, createXML: {status: 'ok', portAdjustMessage: '{"title":"Ports"}'}});
state.dialogs[0].callback(true);
assert.deepEqual(plain(state.posts), [
	{action: 'createDockerNetwork', network: 'proxynet'},
	{action: 'createXML', xml: '/tmp/app.xml', type: 'second', counted: 1},
]);
assert.equal(state.store.ca_port_adjustments, '{"title":"Ports"}', 'port changes on the new network are shown next');
assert.deepEqual(state.loads, ['/Apps/AddContainer?xmlTemplate=default:/tmp/app.xml']);

for (const [reply, text] of [[{error: 'no subnet'}, 'no subnet'], [{}, 'failed'], ['fail', 'failed']]) {
	state = run(note, {createDockerNetwork: reply});
	state.dialogs[0].callback(true);
	assert.equal(state.posts.length, 1, 'the template is left alone when the network was not created');
	assert.equal(state.dialogs[1].options.title, 'Network not created');
	assert.equal(state.dialogs[1].options.text, text);
	assert.deepEqual(state.loads, []);
}
for (const reply of [{error: 'x'}, 'fail']) {
	state = run(note, {createDockerNetwork: {status: 'ok'}, createXML: reply});
	state.dialogs[0].callback(true);
	assert.equal(state.dialogs[1].options.title, 'Network created');
	assert.deepEqual(state.loads, []);
}
console.log('PASS: the popup creates the network only when the user agrees');
