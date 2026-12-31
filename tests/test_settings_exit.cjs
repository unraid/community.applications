// Use the settings form and the Home page order popup in headless Chrome: Exit while nothing
// has changed, Cancel undoes the changes and stays open, and an outside click only closes
// settings that have nothing to lose.
// Uses the installed Chrome. Set CHROME to its path if it is somewhere unusual.
const { assert, report, say } = require('./chatty.cjs');
const { spawnSync } = require("node:child_process");
const fs = require("node:fs");
const os = require("node:os");
const path = require("node:path");
const { pathToFileURL } = require("node:url");

const plugin = path.join(__dirname, "../source/community.applications/usr/local/emhttp/plugins/community.applications");
const read = (file) => fs.readFileSync(path.join(plugin, file), "utf8");
const clicks = read("javascript/clickHandlers.js");
const chrome = [
	process.env.CHROME,
	"/Applications/Google Chrome.app/Contents/MacOS/Google Chrome",
	"/usr/bin/google-chrome",
	"/usr/bin/google-chrome-stable",
	"/usr/bin/chromium",
	"/usr/bin/chromium-browser",
].find((file) => file && fs.existsSync(file));
// A test that did not run is not a pass.
assert.ok(chrome, "Chrome is installed, or CHROME is set to its path");

const pick = (name) => {
	const found = clicks.match(new RegExp(`^function ${name}\\(.*?\\) \\{[\\s\\S]*?^\\}`, "m"));
	assert.ok(found, `${name} exists in the source`);
	return found[0];
};
const overlay = clicks.match(/^\t\$\("\.ca_modal_overlay"\)\.on\("click", function\(\) \{[\s\S]*?^\t\}\);/m);
assert.ok(overlay, "the overlay click handler exists in the source");
const toolbar = read("skins/Narrow/skin.html").match(/<div class='ca_settingsToolbar'>[\s\S]*?\n\t\t<\/div>/);
assert.ok(toolbar, "the settings buttons exist in the skin");

// The part of jQuery that this code uses.
function jq(target) {
	const all = target instanceof Set ? [...target]
		: typeof target !== "string" ? [target]
		: target.trim().startsWith("<") ? [...new DOMParser().parseFromString(target, "text/html").body.childNodes]
		: [...document.querySelectorAll(target)];
	const wrap = (list) => jq(new Set(list));
	const each = (run) => { all.forEach((element, index) => run(element, index)); return self; };
	const nodes = (item) => item.nodeType ? [item] : item.get();
	const matches = (element, test) => typeof test === "function" ? test.call(element) : element.matches(test);
	const self = {
		...all,
		length: all.length,
		get: (index) => index === undefined ? all : all[index],
		first: () => wrap(all.slice(0, 1)),
		find: (selector) => wrap(all.flatMap((element) => [...element.querySelectorAll(selector)])),
		children: (selector) => wrap(all.flatMap((element) => [...element.children]).filter((element) => !selector || element.matches(selector))),
		closest: (selector) => wrap(all.map((element) => element.closest(selector)).filter(Boolean)),
		filter: (test) => wrap(all.filter((element) => matches(element, test))),
		not: (test) => wrap(all.filter((element) => !matches(element, test))),
		is: (selector) => all.some((element) => element.matches(selector)),
		map(run) { const list = all.map((element, index) => run.call(element, index, element)); return { get: () => list }; },
		each: (run) => each((element, index) => run.call(element, index, element)),
		append: (...items) => each((element) => items.forEach((item) => element.append(...nodes(item)))),
		appendTo: (parent) => { parent.append(self); return self; },
		remove: () => each((element) => element.remove()),
		text: (value) => value === undefined ? all.map((element) => element.textContent).join("") : each((element) => { element.textContent = value; }),
		attr: (name, value) => value === undefined ? all[0]?.getAttribute(name) ?? undefined : each((element) => element.setAttribute(name, value)),
		val: (value) => value === undefined ? all[0]?.value : each((element) => { element.value = value; }),
		prop: (name, value) => each((element) => Object.assign(element, typeof name === "object" ? name : { [name]: value })),
		data: (name, value) => {
			if (value === undefined) return all[0]?.testData?.[name];
			return each((element) => { (element.testData ||= {})[name] = value; });
		},
		hasClass: (name) => all.some((element) => element.classList.contains(name)),
		addClass: (name) => each((element) => element.classList.add(name)),
		toggleClass: (name, on) => each((element) => element.classList.toggle(name, on)),
		serialize: () => new URLSearchParams(new FormData(all[0])).toString(),
		off: () => self,
		on(names, selector, run) {
			if (!run) { run = selector; selector = ""; }
			return each((element) => names.split(" ").forEach((name) => element.addEventListener(name.split(".")[0], (event) => {
				const source = selector ? event.target.closest(selector) : element;
				if (source) run.call(source, event);
			})));
		},
		trigger: (name) => each((element) => name === "focus" ? element.focus() : element.dispatchEvent(new Event(name, { bubbles: true, cancelable: true }))),
		sortable: (options) => { window.sorted = options.update; return self; },
	};
	return self;
}

const page = `<!DOCTYPE html><html class="Theme--responsive"><body>
<div class="ca_modal_overlay"></div>
<div class="popUpBack ca_hide"></div>
<div class="sidenav sidenavShow"><div id="sidenavContent"><form class="ca_settingsForm">
	<div class="ca_settingCard"><input type="hidden" name="first" value="no"><input type="checkbox" class="caSettingSwitch" name="first" value="yes" data-default-on="0"></div>
	<div class="ca_settingCard"><input type="checkbox" class="caSettingSwitch" name="second" value="yes" data-default-on="0" checked></div>
	<div class="ca_settingCard"><select class="caSettingSelect" name="format" data-default="A"><option>A</option><option selected>B</option></select></div>
	<div class="ca_settingCard"><input type="text" name="later" value="text"></div>
	<div class="ca_settingCard"><input type="hidden" class="caHomeOrderInput" name="order" value="featured,one,two,three" data-default="featured,three,two,one"></div>
	<div class="ca_settingCard caFactoryResetCard"><input type="checkbox" class="caFactoryReset" name="caFactoryReset" value="1"></div>
</form></div></div>
${toolbar[0].replace(/<\?tr\("(.*?)"\);\?>/g, "[$1]")}
<div class="sweet-alert"><p></p><div class="sa-button-container"><button class="cancel"></button><button class="confirm"></button></div></div>
<script>
${jq}
const $ = jq;
$.contains = (parent, child) => parent.contains(child);
const tr = (text) => text;
let closed = 0, saves = [], popup = null, countdowns = 0;
function closeSidebar() { closed++; }
function caTryClickNchanDone() {}
function addBannerWarning() {}
function caShowReloadNoticeBanner() { countdowns++; }
function postNoSpin(settings, done) { saves.push({ settings, done }); return { fail() {} }; }
// Like SweetAlert: a button calls back and then closes, unless told not to. Until the
// popup has the class "visible" it only closes.
function swal(options, callback) {
	const dialog = document.querySelector(".sweet-alert");
	dialog.className = "sweet-alert showSweetAlert ca_sweetalert_open";
	dialog.querySelector("p").innerHTML = options.text;
	const press = (confirmed, close) => () => {
		if (!dialog.classList.contains("visible")) { swal.close(); return; }
		callback(confirmed);
		if (close !== false) swal.close();
	};
	for (const [name, text, confirmed, close] of [["confirm", options.confirmButtonText, true, options.closeOnConfirm], ["cancel", options.cancelButtonText, false, options.closeOnCancel]]) {
		const button = dialog.querySelector("button." + name);
		button.textContent = text;
		button.disabled = false;
		button.onclick = press(confirmed, close);
	}
}
swal.close = () => { document.querySelector(".sweet-alert").className = "sweet-alert"; };
${["caIsSettingsOpen", "caExitLabel", "caShowHomeOrderPopup", "caBindSettingsFormHandlers"].map(pick).join("\n")}
${overlay[0]}
</script></body></html>`;

// Runs in the browser, after the page's own script.
function checks() {
	const results = [];
	const check = (ok, name) => results.push([!!ok, name]);
	const get = (selector) => document.querySelector(selector);
	const click = (selector) => get(selector).click();
	const form = get(".ca_settingsForm");
	const state = () => $(form).serialize();
	const label = () => get(".caSettingsCancel").textContent;
	const field = (name) => form.querySelector(`[name="${name}"]:not([type="hidden"])`);
	const outside = () => { const before = closed; click(".ca_modal_overlay"); return closed > before; };

	caBindSettingsFormHandlers();
	const start = state();
	check(label() === "[Exit]", "settings opens with a translated Exit");
	check(outside(), "an outside click closes unchanged settings");

	const changes = {
		"a switch": () => field("first").click(),
		"a list": () => $(field("format")).val("A").trigger("change"),
		"a field with no class of its own": () => $(field("later")).val("other").trigger("change"),
		"the Home page order": () => $(".caHomeOrderInput").val("featured,two,one,three").trigger("change"),
		"every default": () => click(".caSettingsDefault"),
		"factory reset": () => field("caFactoryReset").click(),
	};
	for (const [name, change] of Object.entries(changes)) {
		change();
		check(state() !== start && label() === "[Cancel]", `${name}: the button is Cancel after the change`);
		check(!get(".caSettingsSave").classList.contains("ca_disabled"), `${name}: Save can be used`);
		check(!outside(), `${name}: an outside click does not close settings with changes`);
		const before = closed;
		click(".caSettingsCancel");
		check(closed === before, `${name}: Cancel leaves settings open`);
		check(state() === start && label() === "[Exit]", `${name}: Cancel undoes the change and becomes Exit`);
		check(!form.querySelector(":disabled, .ca_settingDisabled"), `${name}: no setting is locked after Cancel`);
		check(window.formHasUnsavedChanges === false, `${name}: the page can be left after Cancel`);
	}
	const beforeExit = closed;
	click(".caSettingsCancel");
	check(closed === beforeExit + 1, "Exit closes settings");

	field("first").click();
	click(".caSettingsSave");
	check(saves.length === 1, "Save sends the settings");
	check(!outside(), "an outside click does not close settings while they are saved");
	field("first").click();
	check(state() === start && !outside(), "undoing the change by hand while saving does not let an outside click close settings");
	saves[0].done({ ok: false });
	check(countdowns === 0 && outside(), "after a failed save, unchanged settings close again");

	const input = $(".caHomeOrderInput");
	const rows = () => [...document.querySelectorAll(".caHomeOrderList > li")].map((row) => row.dataset.section).join();
	const button = (name) => get(`.sweet-alert button.${name}`);
	const open = () => !!get(".showSweetAlert");
	for (const featured of [true, false]) {
		const where = `popup ${featured ? "with" : "without"} Featured`;
		const order = featured ? "featured,one,two,three" : "one,two,three";
		const move = () => { const list = get(".caHomeOrderList"); list.append(list.querySelector("[data-section='one']")); window.sorted(); };
		caShowHomeOrderPopup(input, featured);
		check(button("cancel").textContent === "[Exit]" && button("confirm").textContent === "[Save]" && button("confirm").disabled, `${where}: opens with Exit and a disabled Save`);
		check(!outside(), `${where}: an outside click does not close settings`);
		for (const [name, change] of [["a moved row", move], ["Default", () => click(".caHomeOrderDefault")]]) {
			change();
			check(rows() !== order && button("cancel").textContent === "[Cancel]" && !button("confirm").disabled, `${where}: ${name} gives Cancel and an enabled Save`);
			button("cancel").click();
			check(open() && rows() === order, `${where}: Cancel undoes ${name} and stays open`);
			check(button("cancel").textContent === "[Exit]" && button("confirm").disabled, `${where}: Cancel becomes Exit after ${name}`);
		}
		button("cancel").click();
		check(!open() && state() === start, `${where}: Exit closes it and changes nothing`);

		caShowHomeOrderPopup(input, featured);
		move();
		button("confirm").click();
		check(!open() && input.val() === "featured,two,three,one", `${where}: Save closes it and puts the order in the settings`);
		check(saves.length === 1 && label() === "[Cancel]", `${where}: the order still has to be saved in the settings`);
		click(".caSettingsCancel");
		check(state() === start, `${where}: Cancel in the settings undoes the saved order`);
	}
	return results;
}

const harness = page.replace("</body>", () => `<script>
let result;
try { result = { results: (${checks})() }; } catch (error) { result = { error: String(error.stack), results: [] }; }
document.body.innerHTML = "";
document.body.id = "done";
document.body.textContent = encodeURIComponent(JSON.stringify(result));
</script></body>`);
const work = fs.mkdtempSync(path.join(os.tmpdir(), "ca-settings-"));
try {
	const file = path.join(work, "settings.html");
	fs.writeFileSync(file, harness);
	say(`▶ Starting Chrome to use the settings: ${chrome}`);
	const run = spawnSync(chrome, [
		"--headless=new", "--disable-gpu", "--no-first-run", "--disable-extensions", "--disable-background-networking",
		// The GitHub runner cannot start the Chrome sandbox. The page is our own file.
		...(process.env.CI ? ["--no-sandbox"] : []),
		`--user-data-dir=${path.join(work, "profile")}`, "--dump-dom", pathToFileURL(file).href,
	], { encoding: "utf8", timeout: 60000, maxBuffer: 64 * 1024 * 1024 });
	const output = (run.stdout || "").match(/<body id="done">([^<]*)<\/body>/);
	assert.ok(output, `Chrome finishes using the settings ${run.error || ""} ${output ? "" : (run.stderr || "").slice(-2000)}`);
	const { error, results } = JSON.parse(decodeURIComponent(output[1]));
	for (const [ok, name] of results) report(ok, name);
	assert.ok(!error, `the checks run to the end ${error || ""}`);
	assert.ok(results.length > 60, `more than 60 checks run (${results.length} did)`);
	assert.ok(results.every(([ok]) => ok), "every check passes");
} finally {
	fs.rmSync(work, { recursive: true, force: true, maxRetries: 5 });
}
