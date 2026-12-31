// Lay out the sidebar arrows, the statistics and the row order dialog in headless Chrome,
// with the dialog and table styles of Unraid before 7.2 and of 7.2.
// Uses the installed Chrome. Set CHROME to its path if it is somewhere unusual.
const { assert, report, say } = require('./chatty.cjs');
const { spawnSync } = require("node:child_process");
const fs = require("node:fs");
const os = require("node:os");
const path = require("node:path");
const { pathToFileURL } = require("node:url");

const plugin = path.join(__dirname, "../source/community.applications/usr/local/emhttp/plugins/community.applications");
const read = (file) => fs.readFileSync(path.join(plugin, file), "utf8");
const css = (names) => names.map((name) => read(`skins/Narrow/styles/community.applications${name}.css`)).join("\n");
const apps = read("Apps.page");
const pick = (source, name) => {
	const found = source.match(new RegExp(`^function ${name}\\(.*?\\) \\{[\\s\\S]*?^\\}`, "m"));
	assert.ok(found, `${name} exists in the source`);
	return found[0];
};

// Tasks wait longer on Unraid before 7.2 for the previous dialog to finish closing.
assert.match(apps, /const caTaskStartDelay = <\?=\$responsiveOS \? 250 : 500\?>;/, "tasks wait 500 ms before Unraid 7.2 and 250 ms from 7.2 on");

// A swipe on a row must scroll the rows, so touch screens drag by the icon.
assert.match(read("javascript/clickHandlers.js"), /matchMedia\("\(pointer: coarse\)"\)\.matches;\s*\$list\.sortable\(\{[^}]*handle: touch \? "\.fa-bars" : false/, "touch screens drag a row by its icon only");
assert.match(read("skins/Narrow/styles/community.applications.css"), /@media \(pointer: coarse\) \{\s*\.caHomeOrderList > li \{\s*touch-action: pan-y;/, "a swipe on a row scrolls the list on touch screens");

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

// The parts of the webGUI styles that matter here.
const common = `.sweet-alert { position: fixed; left: 50%; top: 50%; border-style: solid; border-width: thin; text-align: center; }
	.sweet-alert p { position: relative; margin: 0; padding: 0; line-height: normal; }`;
const versions = {
	legacy: {
		root: "Theme--legacyOS Theme--nav-top",
		// SweetAlert sets this margin before the rows are added.
		inline: "margin-top: -118px;",
		css: `html { font-size: 11px; } table { margin-top: -30px; border-collapse: collapse; } ${common}
			.sweet-alert { width: 480px; padding: 17px; margin-left: -260px; overflow: hidden; }
			.sweet-alert h2 { margin: 25px 0; padding: 0; line-height: 40px; }
			.sweet-alert button { margin: 10px 5px 0; }
			${css([".colors", "", ".overrides", ".legacy-colors"])}`,
	},
	7.2: {
		root: "Theme--nav-top",
		inline: "",
		css: `html { font-size: 10px; } ${common}
			.sweet-alert { width: 90vw; max-width: 60rem; max-height: 95vh; padding: 2rem; box-sizing: border-box; transform: translate(-50%, -50%); overflow: auto; }
			.sweet-alert h2 { margin: 0; padding: 0 0 1rem; line-height: 1.5; }
			.sa-button-container { margin-top: 2rem; }
			${css([".colors", "", ".overrides", ".responsive"])}`,
	},
};
const script = `
function $(selector) {
	const all = [...document.querySelectorAll(selector.replace(":visible", ""))];
	return {
		0: all[0], length: all.length,
		first() { return this; },
		is: () => getComputedStyle(all[0]).display !== "none",
		css: (name) => getComputedStyle(all[0])[name],
		outerHeight: () => all[0].offsetHeight + parseFloat(getComputedStyle(all[0]).marginTop),
		addClass(name) { all.forEach((element) => element.classList.add(name)); return this; },
		removeClass(name) { all.forEach((element) => element.classList.remove(name)); return this; },
	};
}
${pick(read("javascript/helpers.js"), "caSyncSidenavBottomPadding")}
${pick(read("javascript/helpers.js"), "caSyncSidenavTop")}
${pick(apps, "slideInSidebar")}`;
const pages = Object.entries(versions).map(([version, { root, inline, css }]) => [version, `<!DOCTYPE html><html class="${root}"><head><style>${css}
* { transition: none !important; animation: none !important; }</style><script>${script}</script></head><body>
<div class="ca_back_to_top" style="display: block"></div>
<div class="sidebar">
	<div class="popupCloseArea"><div class="popupCloseAreaButtons">x</div></div>
	<div class="popupActionsArea"><div class="popupActionsAreaInner"><div class="popupStickyActions"><div class="caButton">Install</div></div></div></div>
	<div class="sidenav sidenavHide" tabindex="-1"><div id="sidenavContent"></div></div>
	<div class="ca_back_to_top caSidebarScroll" style="display: block"></div>
	<div class="ca_move_to_end caSidebarScroll" style="display: block"></div>
</div>
<div class="sweet-alert ca_sweetalert_open showSweetAlert visible" style="display: block; ${inline}">
	<h2>Home page order</h2>
	<p style="display: block"><span>Drag the rows into the order you want.</span></p>
	<div class="sa-button-container"><button class="confirm" disabled>Save</button><button class="cancel">Cancel</button><button class="caHomeOrderDefault">Default</button></div>
</div></body></html>`]);

// Runs in the browser.
async function checks(pages) {
	const failures = [];
	const results = [];
	let count = 0;
	for (const [version, html] of pages) {
		for (const height of [900, 450, 350, 280, 200]) {
			const frame = document.createElement("iframe");
			frame.style.cssText = `width:1200px;height:${height}px;border:0`;
			frame.srcdoc = html;
			const loaded = new Promise((resolve) => { frame.onload = resolve; });
			document.body.append(frame);
			await loaded;
			const doc = frame.contentDocument;
			const get = (selector) => doc.querySelector(selector);
			const box = (selector) => get(selector).getBoundingClientRect();
			const check = (ok, message) => {
				count++;
				results.push([!!ok, `${version} at ${height}px`, message]);
				if (!ok) failures.push(`${version} at ${height}px: ${message}`);
			};

			// Unraid 7.2 defines these two colors itself.
			doc.documentElement.style.setProperty("--green-900", "rgb(18, 122, 5)");
			doc.documentElement.style.setProperty("--brand-red", "rgb(226, 40, 40)");
			const green = "rgb(18, 122, 5)";
			const red = "rgb(226, 40, 40)";
			const color = (selector) => frame.contentWindow.getComputedStyle(get(selector)).backgroundColor;

			// The rows are added once the dialog is open, see caShowHomeOrderPopup().
			get(".sweet-alert > p").insertAdjacentHTML("beforeend", `<div class="caHomeOrderHolder"><ul class="caHomeOrderList">${"<li>Row</li>".repeat(6)}</ul></div>`);
			const dialog = box(".sweet-alert");
			check(Math.abs(dialog.top - (height - dialog.bottom)) <= 2, `the dialog is not centered (${dialog.top} to ${dialog.bottom})`);
			check(dialog.top >= 0 && dialog.bottom <= height, "the dialog runs off the screen");
			// Scripts can also scroll a box that a user cannot, so check that it is scrollable.
			const scrollToEnd = (selector) => {
				const element = get(selector);
				if (element.scrollHeight <= element.clientHeight) return false;
				check(frame.contentWindow.getComputedStyle(element).overflowY === "auto", `${selector} cannot be scrolled`);
				element.scrollTop = 99999;
				return true;
			};
			// Only a very short window needs to scroll more than the rows.
			check(scrollToEnd(".sweet-alert") === (height === 200), "the wrong part of the dialog scrolls");
			for (const button of [".cancel", ".caHomeOrderDefault"]) {
				check(box(button).top >= dialog.top && box(button).bottom <= dialog.bottom, `${button} is out of reach`);
			}
			check(color(".sweet-alert .cancel") === red, "Exit in the Home page order is not red");
			check(color(".sweet-alert .confirm") !== green, "Save in the Home page order is green while there is nothing to save");
			get(".sweet-alert .confirm").disabled = false;
			check(color(".sweet-alert .confirm") === green, "Save in the Home page order is not green while there is something to save");
			scrollToEnd(".caHomeOrderHolder");
			const last = box(".caHomeOrderList > li:last-child");
			const mid = doc.elementFromPoint((last.left + last.right) / 2, (last.top + last.bottom) / 2);
			check(!!mid?.closest(".caHomeOrderList"), "the last row cannot be reached");
			get(".sweet-alert").classList.remove("showSweetAlert", "visible");
			get(".sweet-alert").style.display = "none";
			check(frame.contentWindow.getComputedStyle(get(".sweet-alert")).display === "none", "the dialog does not close");

			// Phones hide the page's own arrows on 7.2, and only those.
			const pageArrow = ".ca_back_to_top:not(.caSidebarScroll)";
			check(box(pageArrow).height > 0, "the page arrow is hidden on a wide screen");
			frame.style.width = "375px";
			if (version !== "legacy") check(box(pageArrow).height === 0, "the page arrow shows on a narrow screen");
			frame.style.width = "1200px";

			// An app is measured while the sidebar is still closed, then the sidebar opens.
			frame.contentWindow.caSyncSidenavBottomPadding();
			frame.contentWindow.slideInSidebar();
			const checkArrows = (rows) => {
				const gap = box(".popupActionsArea").top - box(".ca_move_to_end").bottom;
				check(gap >= 0, `the arrows overlap ${rows} of buttons (${gap})`);
				check(gap <= 12, `the arrows are too high above ${rows} of buttons (${gap})`);
			};
			checkArrows("one row");
			const oneRow = box(".popupActionsArea").height;
			// Uninstall is at the far left and the main action at the far right, also on phones.
			for (const [first, last, name] of [["Remove", "Install", "Reinstall"], ["Uninstall", "Update", "Update"]]) {
				get(".popupStickyActions").innerHTML = `<div class='caButton actionsPopup actionsUninstall'>${first}</div><div class='caButton actionsPopup'>Edit</div><div class='caButton actionsPopup actions${last}'>${name}</div>`;
				for (const width of [1200, 375]) {
					frame.style.width = `${width}px`;
					const row = box(".popupStickyActions");
					const end = row.right - parseFloat(frame.contentWindow.getComputedStyle(get(".popupStickyActions")).paddingRight);
					check(Math.abs(box(".actionsUninstall").left - row.left) <= 1, `${first} is not at the far left at ${width}px wide`);
					check(Math.abs(box(`.actions${last}`).right - end) <= 1, `${name} is not at the far right at ${width}px wide`);
				}
			}
			frame.style.width = "1200px";
			check(color(".actionsUninstall") === red, "Uninstall is not red");
			check(color(".actionsUpdate") === green, "Update is not green");
			get(".popupCloseArea").insertAdjacentHTML("beforeend", "<div class='ca_settingsToolbar'><div class='caButton caSettingsSave ca_disabled'>Save</div><div class='caButton caSettingsCancel'>Cancel</div></div>");
			check(color(".caSettingsSave") !== green, "Save is green while there is nothing to save");
			get(".caSettingsSave").classList.remove("ca_disabled");
			check(color(".caSettingsSave") === green, "Save is not green while there is something to save");
			check(color(".caSettingsCancel") === red, "Cancel is not red");
			get(".ca_settingsToolbar").remove();
			get(".popupStickyActions").innerHTML = "<div class='caButton'>Install the application</div>".repeat(8);
			frame.contentWindow.caSyncSidenavBottomPadding();
			check(box(".popupActionsArea").height > oneRow * 1.4, "the buttons do not wrap");
			checkArrows("two rows");
			// Phones keep the sidebar arrows too.
			frame.style.width = "375px";
			frame.contentWindow.caSyncSidenavBottomPadding();
			for (const arrow of [".ca_back_to_top.caSidebarScroll", ".ca_move_to_end"]) {
				check(box(arrow).height > 0, `${arrow} is hidden on a narrow screen`);
			}
			checkArrows("narrow rows");
			frame.style.width = "1200px";
			frame.contentWindow.caSyncSidenavBottomPadding();
			const space = parseFloat(frame.contentWindow.getComputedStyle(get("#sidenavContent")).paddingBottom);
			check(space >= box(".popupActionsArea").height, `the buttons cover the end of the sidebar (${space})`);

			get("#sidenavContent").innerHTML = "<div class='ca_statistics'><div><table><tr class='caStatisticsHeaderRow'><td><div class='ca_center caLogoIcon'></div></td></tr></table></div></div>";
			// This view has no buttons, and the page's memory warning is behind the sidebar.
			doc.body.insertAdjacentHTML("beforeend", "<div class='caMemoryWarning'>Warning</div>");
			for (const width of [1200, 375]) {
				frame.style.width = `${width}px`;
				const bottom = height - box(".ca_move_to_end").bottom;
				check(Math.abs(bottom - 24) <= 1, `the arrows are not 24px from the bottom without buttons at ${width}px wide (${bottom})`);
			}
			frame.style.width = "1200px";
			get(".caMemoryWarning").remove();
			check(box(".ca_statistics table").top >= box(".ca_statistics").top, "the top of the statistics is cut off");
			get("#sidenavContent").innerHTML = "<div class='moderationContainer'><div class='ca_settingsTitle'>Title</div><table><tr><td>Row</td></tr></table></div>";
			check(box(".moderationContainer table").top >= box(".ca_settingsTitle").bottom, "the repository list covers its title");
			frame.remove();
		}
	}
	return { count, failures, results };
}

const harness = `<!DOCTYPE html><meta charset="utf-8"><body><script>
const pages = JSON.parse(decodeURIComponent("${encodeURIComponent(JSON.stringify(pages))}"));
(${checks})(pages).catch((error) => ({ count: 0, failures: [String(error.stack)], results: [] })).then((result) => {
	document.body.innerHTML = "";
	document.body.id = "done";
	document.body.textContent = encodeURIComponent(JSON.stringify(result));
});
</script></body>`;
const work = fs.mkdtempSync(path.join(os.tmpdir(), "ca-dialog-"));
try {
	const file = path.join(work, "layout.html");
	fs.writeFileSync(file, harness);
	say(`▶ Starting Chrome to measure the layout: ${chrome}`);
	const run = spawnSync(chrome, [
		"--headless=new", "--disable-gpu", "--no-first-run", "--disable-extensions", "--disable-background-networking",
		// The GitHub runner cannot start the Chrome sandbox. The page is our own file.
		...(process.env.CI ? ["--no-sandbox"] : []),
		`--user-data-dir=${path.join(work, "profile")}`, "--window-size=1500,950", "--virtual-time-budget=20000",
		"--dump-dom", pathToFileURL(file).href,
	], { encoding: "utf8", timeout: 60000, maxBuffer: 64 * 1024 * 1024 });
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
	assert.ok(!failures.length, `all ${count} layout checks pass ${failures.length ? `(${failures.length} failed)` : ""}\n${failures.join("\n")}`);
	assert.ok(count > 60, `more than 60 layout checks run (${count} did)`);
	console.log(`${count} layout checks passed`);
} finally {
	fs.rmSync(work, { recursive: true, force: true, maxRetries: 5 });
}
