// A new Unraid header height fits the loaded cards again. It must not fetch a page again,
// because that would replace a restored list and lose its scroll position.
const { assert } = require('./chatty.cjs');
const fs = require("node:fs");
const path = require("node:path");
const vm = require("node:vm");

const source = fs.readFileSync(path.join(__dirname, "../source/community.applications/usr/local/emhttp/plugins/community.applications/Apps.page"), "utf8");
const block = source.match(/\tvar resizeTimer = null;\n\tvar rebaseTimer = null;[\s\S]*?\n(?=\tif \(window\.visualViewport\))/);
assert.ok(block, "the resize handlers exist in the source");

const handlers = {};
const timers = [];
const calls = [];
const page = { window: {}, clearTimeout() {}, setTimeout: (run) => timers.push(run) };
page.$ = () => ({ on: (name, run) => { handlers[name] = run; } });
for (const name of ["caVirtUpdateTopSpacer", "caVirtUpdateBottomSpacer", "caEnsureScrollable", "caSyncSidenavBottomPadding", "caRebaseForViewport"]) {
	page[name] = () => calls.push(name);
}
vm.runInNewContext(block[0], page);
const fire = (name) => {
	calls.length = 0;
	handlers[name]();
	timers.splice(0).forEach((run) => run());
	return calls;
};

assert.ok(fire("caHeaderResize").includes("caEnsureScrollable"), "a new header height fits the cards again");
assert.ok(!calls.includes("caRebaseForViewport"), "a new header height does not fetch a page again");
assert.ok(fire("resize").includes("caEnsureScrollable") && calls.includes("caRebaseForViewport"), "a window resize still does both");
console.log("Header refit tests passed");
