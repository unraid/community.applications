/* The notice on the Add Container page is a warning when Apply would remove a container.
   Every other notice stays an information message. */
const { assert, test } = require('./chatty.cjs');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const page = fs.readFileSync(path.join(__dirname, '../source/community.applications/usr/local/emhttp/plugins/community.applications/ca_browser_back_helper.page'), 'utf8');
const script = page.match(/<script>([^]*?)<\/script>/)[1];

function dialog(note) {
	const dialogs = [];
	const $ = arg => typeof arg === 'function' ? arg() : { is: () => false };
	$.post = () => ({ done() { return this; }, fail() { return this; } });
	const context = {
		$,
		setTimeout: callback => callback(),
		sessionStorage: { getItem: key => key === 'ca_port_adjustments' ? JSON.stringify(note) : null, setItem() {}, removeItem() {} },
		swal: options => dialogs.push(options),
		location: { pathname: '/Apps/AddContainer', search: '' },
	};
	context.window = context;
	vm.runInNewContext(script, context);
	assert.equal(dialogs.length, 1, 'one dialog opens');
	return dialogs[0];
}

test('a notice that asks for it is a warning', () => {
	const shown = dialog({ type: 'warning', title: 'Name already in use', text: 'text' });
	assert.equal(shown.type, 'warning');
	assert.equal(shown.title, 'Name already in use');
});
test('any other notice is information', () => {
	assert.equal(dialog({ title: 'Port conflicts found', text: 'text' }).type, 'info');
});
