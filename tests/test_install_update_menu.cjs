// The menu offers the CA update where the Unraid update banner is hidden.
const assert = require("node:assert/strict");
const fs = require("node:fs");
const path = require("node:path");
const vm = require("node:vm");

const plugin = path.join(__dirname, "../source/community.applications/usr/local/emhttp/plugins/community.applications");
const read = (file) => fs.readFileSync(path.join(plugin, file), "utf8");
const pick = (file, pattern) => {
	const found = read(file).match(pattern);
	assert.ok(found, `${pattern} is missing from ${file}`);
	return found[0];
};

const calls = [];
let checked;
const page = {
	window: {},
	tr: (text) => text,
	post: (_, done) => done({}),
	caPluginUpdateCheck: (name, options, done) => { checked = { name, done }; },
	$: (selector) => {
		const chain = {
			text: (text) => { calls.push(`${selector} text ${text}`); return chain; },
			removeClass: (name) => { calls.push(`${selector} without ${name}`); return chain; },
			hide() {}, show() {},
		};
		return chain;
	},
};
vm.createContext(page);
vm.runInContext(pick("Apps.page", /^function setupActionCentre\(\) \{[\s\S]*?^\}/m), page);

page.setupActionCentre();
assert.equal(checked.name, "community.applications.plg");
checked.done(JSON.stringify({ updateAvailable: false }));
assert.deepEqual(calls, [], "no update, no menu item");
checked.done(JSON.stringify({ updateAvailable: true, version: "2026.12.24b" }));
assert.deepEqual(calls.splice(0), [".caInstallUpdate text Install Update", ".caInstallUpdate without ca_hide"]);

const menu = read("skins/Narrow/skin.html");
const item = "<li class='caMenuItem caInstallUpdate ca_hide'></li>";
assert.ok(menu.includes(item), "Install Update is a menu item");
assert.ok(menu.indexOf(item) < menu.indexOf("class='startupButton"), "Install Update is above Home");

// Clicking it opens the Plugins tab, and the menu handlers on body never select it
let click;
const location = {};
let stopped = false;
vm.runInNewContext(pick("javascript/clickHandlers.js", /^\t\$\("\.menuItems"\)\.on\("click", "\.caInstallUpdate"[\s\S]*?^\t\}\);/m), {
	window: { location },
	$: () => ({ on: (_event, _selector, handler) => { click = handler; } }),
});
click({ stopPropagation: () => { stopped = true; } });
assert.equal(location.href, "/Plugins");
assert.ok(stopped, "the click does not reach body");
console.log("Install Update menu tests passed");
