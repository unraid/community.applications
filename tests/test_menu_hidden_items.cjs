/* Clicking a menu item opens its submenu and never shows another menu item. The Action Centre is
   hidden while it is empty, and it is right below Favourite Repo. */
const { assert, test } = require('./chatty.cjs');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const plugin = path.join(__dirname, '../source/community.applications/usr/local/emhttp/plugins/community.applications');
const skin = fs.readFileSync(path.join(plugin, 'skins/Narrow/skin.html'), 'utf8').replace(/<!--[^]*?-->|<\?[^]*?\?>/g, '')
	/* get_categories() in exec.php fills this list. */
	.replace(/(<span id='category_list'[^>]*>)/, "$1<ul class='caMenu'><li class='categoryMenu caMenuItem' data-category='Backup:'></li><li class='categoryMenu caMenuItem' data-category='MediaApp:'></li><li class='subCategory'><ul><li class='categoryMenu caMenuItem caCategoryAll' data-category='MediaApp:'></li></ul></li></ul>");
const handlers = fs.readFileSync(path.join(plugin, 'javascript/clickHandlers.js'), 'utf8').match(/^\t\$\("body"\)\.on\("click", *"\.caMenuItem", *function[^]*?^\t\}\);/gm);

/* The li and ul elements of the real menu, in a tree. */
function readMenu() {
	const items = [];
	let parent = { children: [] };
	for (const [, closing, tag, attributes] of skin.matchAll(/<(\/?)(li|ul)\b([^>]*)>/g)) {
		if (closing) {
			parent = parent.parent || parent;
			continue;
		}
		const attribute = name => (attributes.match(new RegExp(`\\s${name}='([^']*)'`)) || [])[1];
		const item = { tag, parent, children: [], classes: new Set((attribute('class') || '').split(/\s+/)), category: attribute('data-category'), shown: false };
		parent.children.push(item);
		parent = item;
		items.push(item);
	}
	return items;
}

/* Click a menu item. Returns what the click showed. */
function click(find) {
	const items = readMenu();
	const clicked = items.filter(find);
	assert.equal(clicked.length, 1, 'one menu item is clicked');
	const wrap = list => ({
		length: list.length,
		hasClass: name => list.some(item => item.classes.has(name)),
		addClass(name) { list.forEach(item => item.classes.add(name)); return this; },
		removeClass(name) { list.forEach(item => item.classes.delete(name)); return this; },
		attr: () => undefined,
		data: () => list.length ? list[0].category : undefined,
		parent: () => wrap(list.map(item => item.parent)),
		closest: () => wrap([]),
		next: selector => wrap(list.map(item => item.parent.children[item.parent.children.indexOf(item) + 1])
			.filter(item => item && (!selector || item.classes.has(selector.slice(1))))),
		show() { list.forEach(item => { item.shown = true; }); return this; },
	});
	const run = [];
	vm.runInNewContext(handlers.join('\n'), {
		$: what => what === 'body' ? { on: (event, selector, callback) => { run.push(callback); } }
			: typeof what === 'string' ? wrap(items.filter(item => item.classes.has(what.slice(1)))) : wrap([what]),
		caHideUnselectedSubs() {},
		scrollToTop() {},
		closeMenu() {},
	});
	run.forEach(callback => callback.call(clicked[0]));
	return { shown: items.filter(item => item.shown), clicked: clicked[0] };
}

test('Favourite Repo does not show the Action Centre', () => {
	const { shown, clicked } = click(item => item.classes.has('favouriteRepo'));
	assert.ok(clicked.classes.has('selectedMenu'), 'the click selects Favourite Repo');
	assert.deepEqual(shown.map(item => [...item.classes].join(' ')), []);
});
test('a category without a submenu shows nothing', () => {
	assert.equal(click(item => item.category === 'Backup:').shown.length, 0);
});
for (const category of ['new', 'installed_apps', 'previous_apps', 'MediaApp:']) {
	test(`${category} opens its own submenu`, () => {
		const { shown, clicked } = click(item => item.category === category && !item.classes.has('caCategoryAll'));
		assert.equal(shown.length, 1);
		assert.ok(shown[0].classes.has('subCategory'));
		assert.ok(shown[0] === clicked.parent.children[clicked.parent.children.indexOf(clicked) + 1], 'it is the submenu right below the item');
	});
}
