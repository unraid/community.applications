// Cancelling the disclaimer says that installs are disabled, in the banner and above the apps.
const assert = require("node:assert/strict");
const fs = require("node:fs");
const path = require("node:path");
const vm = require("node:vm");

const plugin = path.join(__dirname, "../source/community.applications/usr/local/emhttp/plugins/community.applications");
const source = fs.readFileSync(path.join(plugin, "Apps.page"), "utf8");
const found = source.slice(source.indexOf("title: \"<?tr(\"Disclaimer\");?>\"")).match(/function (\(isConfirm\) \{[\s\S]*?\n\t\t\})\);/);
assert.ok(found, "the disclaimer's callback is missing from Apps.page");
const callback = found[1].replace(/<\?tr\("(.*?)"\);\?>/g, "$1");

function answer(isConfirm) {
	const calls = { banner: [], page: [], shown: false, posted: [] };
	const page = {
		addBannerWarning: (...args) => { calls.banner.push(args); },
		updateContent() {},
		post: (request) => { calls.posted.push(request.action); },
		$: (selector) => {
			const chain = {
				show() {},
				html: (text) => { if (selector === ".caInstallsDisabled") calls.page.push(text); return chain; },
				removeClass: (name) => { if (selector === ".caInstallsDisabled" && name === "ca_hide") calls.shown = true; return chain; },
			};
			return chain;
		},
	};
	vm.runInNewContext(`(function ${callback})(${isConfirm})`, page);
	return calls;
}

const cancelled = answer(false);
assert.equal(cancelled.banner.length, 1);
assert.deepEqual(cancelled.banner[0].slice(1), [true, true], "the banner keeps its warning style and cannot be closed");
assert.deepEqual(cancelled.page, [cancelled.banner[0][0]], "the page shows the banner's message");
assert.match(cancelled.page[0], /Installations of apps disabled.*window\.location\.reload\(\).*Click here/);
assert.ok(cancelled.shown, "the message is shown");

const accepted = answer(true);
assert.deepEqual(accepted.posted, ["dismiss_warning"]);
assert.deepEqual([accepted.banner, accepted.page, accepted.shown], [[], [], false], "accepting shows no message");
console.log("Installs disabled message tests passed");
