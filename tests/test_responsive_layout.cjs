// Lay out the real CA markup and stylesheets in headless Chrome and check where things
// end up, at each width, in both Unraid layouts and at each Unraid font size.
// Uses the installed Chrome. Set CHROME to its path if it is somewhere unusual.
const { assert, report, say } = require('./chatty.cjs');
const { spawnSync } = require("node:child_process");
const fs = require("node:fs");
const os = require("node:os");
const path = require("node:path");
const { pathToFileURL } = require("node:url");

const plugin = path.join(__dirname, "../source/community.applications/usr/local/emhttp/plugins/community.applications");
const styles = path.join(plugin, "skins/Narrow/styles");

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

// The skin without its PHP and scripts. Translated text is kept.
const skin = fs.readFileSync(path.join(plugin, "skins/Narrow/skin.html"), "utf8")
	.replace(/<\?(?:php)?\s*tr\(\s*(["'])(.*?)\1\s*\);?\s*\?>/g, "$2")
	.replace(/<\?[\s\S]*?\?>/g, "")
	.replace(/<script>[\s\S]*?<\/script>/g, "");
// The real functions that measure the page and open the menu, with the little jQuery they need.
const read = (file) => fs.readFileSync(path.join(plugin, file), "utf8");
const pick = (file, pattern) => {
	const found = read(file).match(pattern);
	assert.ok(found, `${pattern} is in ${file}`);
	return found[0];
};
const realFunction = (file, name) => pick(file, new RegExp(`function ${name}\\(\\) \\{[\\s\\S]*?\\n\\}`));
pick("skins/Narrow/skin.html", /\bcaTrackUnraidHeaderHeight\(\);\s*caTrackVisibleHeight\(\);/);
// The banner is fitted on every Unraid version, so the call is after the version check.
pick("skins/Narrow/skin.html", /<\?php \} \?>\s*caTrackBanner\(\);/);
const script = `<script>
function $(target) {
	const all = typeof target === "string" ? [...document.querySelectorAll(target)] : [target];
	const chain = (run) => (...args) => { all.forEach((element) => run(element, ...args)); return $(target); };
	return {
		0: all[0],
		length: all.length,
		outerHeight: () => all[0].offsetHeight,
		hasClass: (name) => all.some((element) => element.classList.contains(name)),
		css: (name, ...value) => {
			if (!value.length) return getComputedStyle(all[0])[name];
			all.forEach((element) => element.style.setProperty(name, value[0]));
			return $(target);
		},
		addClass: chain((element, name) => element.classList.add(name)),
		removeClass: chain((element, name) => element.classList.remove(name)),
		scrollTop: chain((element, top) => { element.scrollTop = top; }),
		each: chain((element, run) => run.call(element)),
		on: chain((element, name, run) => element.addEventListener(name.split(".")[0], run)),
		trigger: chain((element, name) => element.dispatchEvent(new Event(name))),
	};
}
function caHideUnselectedSubs() {}
// Headless Chrome draws no frames here, so its own observer never runs. This one reports
// the watched elements that changed height when the test calls it. Like a real one, it
// also reports each element once at the start.
const watched = [];
window.ResizeObserver = class {
	constructor(run) { this.run = run; }
	observe(element) { watched.push({ run: this.run, element, height: null }); }
};
function reportResizes() {
	watched.filter((item) => item.height !== item.element.offsetHeight).forEach((item) => {
		item.height = item.element.offsetHeight;
		item.run();
	});
}
${["caSyncUnraidHeaderHeight", "caTrackUnraidHeaderHeight", "caSyncVisibleHeight", "caTrackVisibleHeight", "caFitBanner", "caTrackBanner", "closeMenu"].map((name) => realFunction("javascript/helpers.js", name)).join("\n")}
${realFunction("Apps.page", "showMenu")}
function bindMenuButtons() {
	${pick("javascript/clickHandlers.js", /\$\("\.showMenuButton"\)\.on\("click".*/)}
	${pick("javascript/clickHandlers.js", /\$\("\.closeMenuButton"\)\.on\("click".*/)}
}
</script>`;
const responsiveCss = fs.readFileSync(path.join(styles, "community.applications.responsive.css"), "utf8");
const legacyCss = fs.readFileSync(path.join(styles, "community.applications.legacy-colors.css"), "utf8");
// Unraid's own banner rules before 7.2. The line-height there is 38px. Safari's text-only
// zoom makes it taller than the banner, as here.
const oldUnraidCss = `
.upgrade_notice { left: 50%; transform: none; margin-left: -480px; width: 900px; max-width: none; height: 38px; line-height: 48px; padding: 0; box-sizing: content-box; border: 1px solid; }
a.bannerDismiss { float: right; margin-right: 1rem; }
.upgrade_notice .bannerDismiss { position: static; transform: none; }`;
const css = [
	path.join(__dirname, "fixtures/dynamix/layout.css"),
	// Same order as Apps.page on Unraid 7.2 and newer.
	...["colors", "", "overrides"].map((name) => path.join(styles, ["community.applications", name, "css"].filter(Boolean).join("."))),
].map((file) => fs.readFileSync(file, "utf8")).join("\n");

const page = `<!DOCTYPE html><html class="Theme--responsive"><head><style>${css}
</style><style id="responsive">${responsiveCss}</style><style class="legacy" media="not all">${oldUnraidCss}</style><style class="legacy" media="not all">${legacyCss}</style><style>
* { transition: none !important; animation: none !important; }</style>${script}</head><body>
<div class="upgrade_notice" style="display:none"></div>
<div id="header"></div><div id="menu"><div>Tabs</div><div>Buttons</div></div>
${skin}
<div id="footer"></div></body></html>`;

// Runs in the browser.
async function checks(html) {
	const failures = [];
	const results = [];
	let count = 0;
	// Safari draws the Unraid header and tabs taller than Chrome.
	for (const layout of ["nav-top", "sidebar", "nav-top tall", "sidebar tall"]) {
		// The last two are phones on their side.
		for (const [width, height] of [...[1400, 1281, 1280, 1025, 1024, 800, 768, 767, 700, 390, 320].map((w) => [w, 700]), [844, 390], [667, 375]]) {
			for (const font of [56.25, 62.5, 68.75]) {
				const frame = document.createElement("iframe");
				frame.style.cssText = `width:${width}px;height:${height}px;border:0`;
				frame.srcdoc = html;
				const loaded = new Promise((resolve) => { frame.onload = resolve; });
				document.body.append(frame);
				await loaded;
				const doc = frame.contentDocument;
				const root = doc.documentElement;
				const get = (selector) => doc.querySelector(selector);
				const box = (selector) => get(selector).getBoundingClientRect();
				const style = (selector) => frame.contentWindow.getComputedStyle(get(selector));
				const middle = (selector) => { const r = box(selector); return [(r.left + r.right) / 2, (r.top + r.bottom) / 2]; };
				const on = (x, y, selector) => !!doc.elementFromPoint(x, y)?.closest(selector);
				const phone = width <= 767;
				const headerHidden = width < 1024;
				const [theme, tall] = layout.split(" ");
				const sidebar = theme === "sidebar";
				let state = "page";
				const check = (ok, message) => {
					count++;
					results.push([!!ok, `${layout} ${width}x${height} font ${font}% ${state}`, message]);
					if (!ok) failures.push(`${layout} ${width}x${height} font ${font}% ${state}: ${message}`);
				};
				const near = (a, b, within, message) => check(Math.abs(a - b) <= within, `${message} (${Math.round(a)} and ${Math.round(b)})`);

				root.classList.add(`Theme--${theme}`);
				root.style.setProperty("--custom-font-size", `${font}%`);
				// Stands in for the real one, so the test can open an on-screen keyboard.
				const view = Object.assign(new EventTarget(), { height });
				Object.defineProperty(frame.contentWindow, "visualViewport", { value: view });
				frame.contentWindow.caTrackUnraidHeaderHeight();
				frame.contentWindow.caTrackVisibleHeight();
				frame.contentWindow.caTrackBanner();
				frame.contentWindow.bindMenuButtons();
				// The Unraid header fills in after CA starts.
				let refits = 0;
				frame.contentWindow.addEventListener("caHeaderResize", () => { refits++; });
				frame.contentWindow.reportResizes();
				check(refits === 0, "the cards are fitted again although the Unraid header did not change");
				for (const part of tall ? ["tallHeader", "tallTabs"] : []) {
					refits = 0;
					root.classList.add(part);
					frame.contentWindow.reportResizes();
					check((refits > 0) === (part === "tallHeader" ? !headerHidden : !sidebar), `wrong card refit after ${part}`);
				}
				for (const button of doc.querySelectorAll(".dockerSearch, .templateSearch")) button.classList.remove("ca_hide");
				get("#sortByButton").innerHTML = "<span class='caBtnLabel'>Sort</span>";

				// The Unraid header and menu.
				const chromeBottom = sidebar ? box("#header").bottom : Math.max(box("#header").bottom, box("#menu").bottom);
				check((style("#header").display === "none") === headerHidden, `the Unraid header is ${headerHidden ? "shown" : "hidden"}`);
				check(style(".caInstallUpdate").display === "none", "Install Update shows without an update");
				get(".caInstallUpdate").classList.remove("ca_hide");
				check((style(".caInstallUpdate").display !== "none") === headerHidden, `Install Update is ${headerHidden ? "hidden" : "shown"}`);
				// Unraid shows and hides its banner with an inline style, and changes the message.
				const banner = get(".upgrade_notice");
				const say = async (message) => { banner.innerHTML = message; await null; };
				// As a block, the text is as tall as its line in every font.
				const short = "<span style='display:inline-block'>Short</span>";
				const long = `<span style='display:inline-block'>${"A long message. ".repeat(16)}</span><a class='bannerDismiss'></a>`;
				// Browser zoom can round these 1px apart, see caFitBanner().
				const fits = () => banner.scrollWidth <= banner.offsetWidth + 1;
				const size = () => parseFloat(style(".upgrade_notice").fontSize);
				const centered = () => {
					near(middle(".upgrade_notice span")[1], middle(".upgrade_notice")[1], 1, "the message is not centered");
					// Safari's text-only zoom enlarges a fixed line-height too much.
					near(parseFloat(style(".upgrade_notice").lineHeight), size() * 1.2, 0.5, "the banner has a fixed line-height");
				};
				const parts = [".searchArea", ".ca_display_area", ...(phone ? [] : [".menuItems"])];
				const tops = () => parts.map((part) => box(part).top);
				const before = tops();
				const menuTop = box("#menu").top;
				check(doc.querySelectorAll(".upgrade_notice").length === 1, "there is a second banner");
				banner.style.display = "block";
				await say(short);
				const fullSize = size();
				const notice = box(".upgrade_notice");
				near(notice.top, 0, 1, "the banner is not at the top");
				if (headerHidden) {
					near(notice.left, sidebar && !phone ? 65 : 0, 1, "the banner does not start at the left edge");
					near(notice.right, width, 1, "the banner does not reach the right edge");
					if (!sidebar) near(box("#menu").top, notice.bottom, 1, "the Unraid tabs are not under the banner");
					else check(box("#menu").top === menuTop, "the Unraid menu moves for the banner");
					check((sidebar ? notice : box("#menu")).bottom <= box(".searchArea").top + 1, "the search row is covered");
					check(on(notice.left + 20, notice.top + 5, ".upgrade_notice"), "something covers the banner");
					centered();
					const moved = tops();
					moved.forEach((top, part) => near(top - before[part], notice.height, 1, `${parts[part]} does not move down for the banner`));
					await say(long);
					check(fits(), "a long message does not fit in the banner");
					check(box(".upgrade_notice span").right <= box(".upgrade_notice .bannerDismiss").left, "the message runs under the dismiss button");
					check(phone ? size() < fullSize : size() <= fullSize, "the text of a long message is not smaller");
					check(box(".upgrade_notice").height === notice.height && String(tops()) === String(moved), "the page jumps when the message changes");
					if (width === 800) {
						frame.style.width = "390px";
						frame.contentWindow.dispatchEvent(new Event("resize"));
						check(fits(), "the message does not fit after the window is made narrower");
						const small = size();
						frame.style.width = "1400px";
						frame.contentWindow.dispatchEvent(new Event("resize"));
						check(small < fullSize && size() === fullSize, "the text stays small after the window is made wide");
						frame.style.width = `${width}px`;
						frame.contentWindow.dispatchEvent(new Event("resize"));
					}
					await say(short);
					check(size() === fullSize, "a short message keeps the small text");
				} else {
					check(String(tops()) === String(before) && box("#menu").top === menuTop, "the page moves for the banner although the Unraid header shows");
					await say(long);
					check(size() === fullSize, "the banner text shrinks although it may wrap");
				}
				if (width === 1400) {
					// Unraid before 7.2 loads the legacy file instead. Its banner has a fixed width.
					state = "before 7.2";
					get("#responsive").disabled = true;
					doc.querySelectorAll(".legacy").forEach((sheet) => { sheet.media = "all"; });
					root.classList.add("Theme--legacyOS");
					await say(short);
					const old = box(".upgrade_notice");
					const legacySize = size();
					check(old.width === 902 && old.height === 40, "the banner is not the size Unraid makes it");
					check(banner.style.fontSize === "", "a short message shrinks");
					centered();
					await say(long);
					check(fits() && size() < legacySize, "a long message does not shrink to fit");
					centered();
					const dismiss = box(".upgrade_notice .bannerDismiss");
					check(dismiss.width > 0 && dismiss.top > old.top && dismiss.bottom < old.bottom && dismiss.right < old.right, "the dismiss button is not in the banner");
					check(box(".upgrade_notice span").right <= dismiss.left, "the message runs under the dismiss button");
					get("#searchBox").focus();
					check(doc.activeElement !== get("#searchBox"), "the off-screen search box can take the focus");
					root.classList.remove("Theme--legacyOS");
					doc.querySelectorAll(".legacy").forEach((sheet) => { sheet.media = "not all"; });
					get("#responsive").disabled = false;
					state = "page";
				}
				banner.style.display = "none";
				check(String(tops()) === String(before) && box("#menu").top === menuTop, "the page does not move back up without a banner");
				check(box(".searchArea").top >= chromeBottom - 1, "the search row is under the Unraid header or tabs");
				check(box(".searchArea").top <= chromeBottom + 15, "there is a big gap above the search row");
				if (sidebar && !phone) {
					check(on(10, 5, "#menu") && on(30, 40, "#menu"), "the Unraid header or a banner covers the Unraid menu");
				}

				// The search row.
				const search = phone ? "#searchFilter .searchButton" : ".caDesktopSearchInline";
				// The box of the phone search is off screen. On a desktop its focus goes to the visible box, so Tab
				// has to skip it there. On a phone Tab opens the search with it.
				get("#searchBox").focus();
				check((doc.activeElement === get("#searchBox") && get("#searchBox").tabIndex >= 0) === phone, `the off-screen search box ${phone ? "cannot" : "can"} take the focus`);
				get("#searchBox").blur();
				// Phones have no room for the logs icon. The Info sidebar has a button for it.
				check((style(".caInstallLogs").display === "none") === phone, `the logs icon is ${phone ? "shown" : "hidden"}`);
				const icons = [...(phone ? [] : [".caInstallLogs"]), ".caCreditsInfo", ".caSettingsGear"];
				for (const icon of icons) {
					near(middle(icon)[1], middle(search)[1], 2, `${icon} is not level with the search bar`);
					check(get(icon).textContent.trim() === "", `${icon} has a label`);
				}
				check(icons.every((icon, i) => !i || box(icons[i - 1]).right <= box(icon).left), "the icons are not in the order logs, info, settings");
				near(box(icons.at(-1)).right, width, 30, "the icons are not at the right end of the row");
				if (width > 1024) near(box(search).left, box("#templates_content").left, 12, "the search bar is not lined up with the cards");
				else check(box(search).left < 100, "the search bar is not at the left");
				for (const label of ["#sortByButton", ".dockerSearch", ".templateSearch"]) {
					const shown = style(`${label} .caBtnLabel`).display !== "none";
					check(shown === (width > 1280), `the ${label} label is ${width > 1280 ? "hidden" : "shown"}`);
				}

				// The phone menu.
				if (phone) {
					state = "menu open";
					const gear = middle(".caSettingsGear");
					const show = box(".showMenuButton");
					get(".showMenuButton").click();
					const blur = box(".ca_modal_overlay");
					near(blur.top, chromeBottom, 6, "the blur does not start at the Unraid header or tabs");
					check(blur.top >= chromeBottom - 1, "the blur covers the Unraid header or tabs");
					near(blur.left, sidebar ? 65 : 0, 1, "the blur does not start at the left");
					check(blur.right === width && blur.bottom === height, "the blur does not reach the right and bottom edges");
					check(on(...gear, ".ca_modal_overlay"), "the search row is above the blur");
					check(on(width - 20, height - 60, ".ca_modal_overlay"), "the cards are above the blur");
					check(on(...middle(".closeMenuButton"), ".closeMenuButton"), "the close button cannot be clicked");
					check(on(blur.left + 60, height - 60, ".menuItems"), "the menu cannot be clicked");
					near(box(".closeMenuButton").top, show.top, 2, "the close button is not level with the show button");
					near(box(".mobileMenu").top, blur.top, 1, "the menu background does not reach the Unraid header");
					near(box(".mobileMenu").right, box(".menuItems").right, 1, "the menu background is not as wide as the menu");
					check(style(".mobileMenu").backgroundColor === style(".menuItems").backgroundColor, "the space above the menu has another background");
					if (sidebar) check(on(10, 30, "#menu"), "the Unraid header or a banner covers the Unraid menu");
					doc.body.classList.add("caFatalError");
					for (const part of [".mobileMenu", ".closeMenuButton", ".menuItems"]) {
						check(style(part).visibility === "hidden", `${part} shows under the fatal error banner`);
					}
					doc.body.classList.remove("caFatalError");
					get(".closeMenuButton").click();
					check(!on(...middle(".showMenuButton"), ".mobileMenu, .ca_modal_overlay"), "the close button does not close the menu");

					// With the sidebar, the open menu makes the banner narrower.
					banner.style.display = "block";
					await say(long);
					const closedSize = size();
					get(".showMenuButton").click();
					check(fits(), "the message does not fit after the menu opens");
					get(".closeMenuButton").click();
					check(size() === closedSize, "the text stays small after the menu closes");
					banner.style.display = "none";

					state = "search open";
					const row = middle(".caSettingsGear");
					doc.body.classList.add("ca_searchModalOpen");
					const list = doc.createElement("ul");
					list.innerHTML = "<li class='caButton'>a long suggestion</li>".repeat(60);
					const wrap = doc.createElement("div");
					wrap.className = "awesomplete";
					get("#searchBox").replaceWith(wrap);
					wrap.innerHTML = "<input id='searchBox' type='text'>";
					wrap.append(list);
					const popup = box("#searchFilter");
					near(popup.top, 0, 15, "the popup is not at the top");
					near(popup.left, 0, 15, "the popup is not at the left edge");
					near(popup.right, width, 15, "the popup is not at the right edge");
					check(popup.bottom <= height, "the popup runs off the screen");
					const scrim = box(".ca_modal_overlay");
					check(scrim.top === 0 && scrim.left === 0 && scrim.right === width && scrim.bottom === height, "the blur does not cover the screen");
					check(style(".caSettingsGear").visibility === "hidden", "the search row shows above the blur");
					check(row[1] < popup.bottom || on(...row, ".ca_modal_overlay"), "the search row can be clicked");
					list.scrollTop = 99999;
					const last = list.lastElementChild.getBoundingClientRect();
					check(on(last.left + 5, last.top + 5, "li"), "the last suggestion cannot be reached");
					check(on(...middle("#searchBox"), "#searchBox"), "the search box scrolls away with the suggestions");
					view.height = Math.round(height * 0.55);
					view.dispatchEvent(new Event("resize"));
					list.scrollTop = 99999;
					check(list.lastElementChild.getBoundingClientRect().bottom <= view.height, "the last suggestion is behind the on-screen keyboard");
					doc.body.classList.remove("ca_searchModalOpen");
				}

				// Only release notes show Unraid's close button, see openChanges() in Apps.page.
				state = "popup open";
				const popup = doc.createElement("div");
				popup.className = "sweet-alert nchan";
				popup.innerHTML = "<a class='nchan-close'>x</a>";
				doc.body.append(popup);
				check(style(".nchan-close").display === "none", "a task shows the close button");
				doc.body.classList.add("caChangesOpen");
				check(style(".nchan-close").display !== "none", "release notes have no close button");
				doc.body.classList.remove("caChangesOpen");
				popup.remove();

				// The sidebar with an app's details.
				state = "sidebar open";
				get(".sidenav").classList.replace("sidenavHide", "sidenavShow");
				check(style("#footer").visibility === "hidden" || style("#footer").display === "none", "the Unraid footer shows");
				near(box(".sidenav").bottom, height, 1, "the sidebar does not reach the bottom");
				near(box(".popupActionsArea").bottom, height, 1, "the action buttons are not at the bottom");
				near(box(".popupCloseArea").top, 0, 1, "the sidebar does not reach the top");
				for (const y of [5, height / 2, height - 5]) check(on(5, y, ".ca_modal_overlay"), `the blur does not cover the page at ${y}px`);
				get("#sidenavContent").innerHTML = get("#caCredits").innerHTML;
				check(doc.querySelectorAll(".caCreditsInstallLogs.ca_hide").length === doc.querySelectorAll(".caCreditsInstallLogs").length, "an Install Logs button shows before CA knows there is a log");
				doc.querySelectorAll(".caCreditsInstallLogs").forEach((button) => button.classList.remove("ca_hide"));
				const logButtons = [...doc.querySelectorAll(".caCreditsActions .caCreditsInstallLogs, #sidenavContent .caCreditsInstallLogs")].filter((button) => button.getClientRects().length);
				check(logButtons.length === 1, `the Info sidebar does not have exactly one Install Logs button (${logButtons.length})`);
				get("#sidenavContent").innerHTML = "";
				get(".sidenav").classList.replace("sidenavShow", "sidenavHide");
				check(style("#footer").visibility === "visible", "the Unraid footer does not come back");

				if (width === 1024) {
					state = "window made narrower";
					frame.style.width = "1023px";
					frame.contentWindow.caSyncUnraidHeaderHeight();
					check(style("#header").display === "none", "the Unraid header is shown");
					near(box(".searchArea").top, sidebar ? 0 : box("#menu").bottom, 15, "the space of the hidden Unraid header is still reserved");
				}
				frame.remove();
			}
		}
	}
	return { count, failures, results };
}

const harness = `<!DOCTYPE html><meta charset="utf-8"><body><script>
const html = decodeURIComponent("${encodeURIComponent(page)}");
(${checks})(html).catch((error) => ({ count: 0, failures: [String(error.stack)], results: [] })).then((result) => {
	document.body.innerHTML = "";
	document.body.id = "done";
	document.body.textContent = encodeURIComponent(JSON.stringify(result));
});
</script></body>`;

// The setting that hid the Unraid header is gone, so nothing may bring it back.
for (const file of ["default.cfg", "Apps.page", "include/exec.php", "javascript/clickHandlers.js", "skins/Narrow/skin.html"]) {
	assert.ok(!/useWholeDisplayWindow/i.test(fs.readFileSync(path.join(plugin, file), "utf8")), `${file} no longer has the "Use whole display window" setting`);
}

const work = fs.mkdtempSync(path.join(os.tmpdir(), "ca-layout-"));
try {
	const file = path.join(work, "layout.html");
	fs.writeFileSync(file, harness);
	say(`▶ Starting Chrome to measure the layout: ${chrome}`);
	const run = spawnSync(chrome, [
		"--headless=new", "--disable-gpu", "--no-first-run", "--disable-extensions", "--disable-background-networking",
		// The GitHub runner cannot start the Chrome sandbox. The page is our own file.
		...(process.env.CI ? ["--no-sandbox"] : []),
		`--user-data-dir=${path.join(work, "profile")}`, "--window-size=1500,900", "--virtual-time-budget=60000",
		"--dump-dom", pathToFileURL(file).href,
	], { encoding: "utf8", timeout: 90000, maxBuffer: 64 * 1024 * 1024 });
	const output = (run.stdout || "").match(/<body id="done">([^<]*)<\/body>/);
	assert.ok(output, `Chrome finishes measuring the layout ${run.error || ""} ${output ? "" : (run.stderr || "").slice(-2000)}`);
	const { count, failures, results } = JSON.parse(decodeURIComponent(output[1]));
	// The messages name the problem, so a pass means the problem is not there.
	let place = "";
	for (const [ok, where, problem] of results) {
		if (where !== place) say(`\n▶ Layout in Chrome: ${where}`);
		place = where;
		report(ok, ok ? `no problem with: ${problem}` : problem);
	}
	assert.ok(!failures.length, `all ${count} layout checks pass ${failures.length ? `(${failures.length} failed)` : ""}\n${failures.slice(0, 40).join("\n")}`);
	assert.ok(count > 1000, `more than 1000 layout checks run (${count} did)`);
	console.log(`${count} layout checks passed`);
} finally {
	fs.rmSync(work, { recursive: true, force: true, maxRetries: 5 });
}
