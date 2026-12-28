// A phone scrolls the page to keep the search box above its keyboard. Live search must
// not undo that while the user types, and the page must go back once they leave the box.
const { assert } = require('./chatty.cjs');
const fs = require("node:fs");
const path = require("node:path");
const vm = require("node:vm");

const scripts = path.join(__dirname, "../source/community.applications/usr/local/emhttp/plugins/community.applications/javascript");
const helpers = fs.readFileSync(path.join(scripts, "helpers.js"), "utf8");
const source = ["scrollToTop", "caResetPageScrollAfterSearch"].map((name) => {
	const found = helpers.match(new RegExp(`function ${name}\\(\\) \\{[\\s\\S]*?\\n\\}`));
	assert.ok(found, `${name}() exists in the source`);
	return found[0];
}).join("\n");

const page = { focused: true, top: 80, timers: [] };
const mainArea = { scrollTop: 500 };
const context = vm.createContext({
	setTimeout: (callback) => page.timers.push(callback),
	$: (selector) => {
		if (selector === ".mainArea") return [mainArea];
		if (selector === "#caInlineSearchBox") return { is: () => page.focused };
		assert.equal(selector, "html,body", "only the page itself is scrolled besides the list");
		return { animate: (to) => { page.top = to.scrollTop; }, scrollTop: (top) => { page.top = top; } };
	},
});
vm.runInContext(source, context);
const runTimers = () => page.timers.splice(0).forEach((callback) => callback());

context.scrollToTop();
assert.equal(page.top, 80, "a live search leaves the page where the keyboard put it");
assert.equal(mainArea.scrollTop, 0, "a live search shows the results from the top");

context.caResetPageScrollAfterSearch();
assert.equal(page.top, 80, "the page waits so a tap still lands on its target");
runTimers();
assert.equal(page.top, 80, "the page stays if the search box got the focus back");

page.focused = false;
context.caResetPageScrollAfterSearch();
runTimers();
assert.equal(page.top, 0, "the page goes back once the search box is left");

page.top = 80;
context.scrollToTop();
assert.equal(page.top, 0, "other navigation still scrolls the page to the top");

assert.match(fs.readFileSync(path.join(scripts, "clickHandlers.js"), "utf8"),
	/\.on\("blur", "#caInlineSearchBox", caResetPageScrollAfterSearch\)/, "leaving the search box resets the page");
console.log("Search page scroll tests passed");
