// Open and close the sidebar, the menu and the popups in headless Chrome, and check that
// they slide or fade and that the blur behind them fades over the same time.
// Uses the installed Chrome. Set CHROME to its path if it is somewhere unusual.
const { assert, report, say } = require('./chatty.cjs');
const { spawnSync } = require("node:child_process");
const fs = require("node:fs");
const os = require("node:os");
const path = require("node:path");
const { pathToFileURL } = require("node:url");

const plugin = path.join(__dirname, "../source/community.applications/usr/local/emhttp/plugins/community.applications");
const read = (file) => fs.readFileSync(path.join(plugin, file), "utf8");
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

const realFunction = (file, name) => {
	const found = read(file).match(new RegExp(`function ${name}\\(\\) \\{[\\s\\S]*?\\n\\}`));
	assert.ok(found, `${name}() is in ${file}`);
	return found[0];
};
const skin = read("skins/Narrow/skin.html").replace(/<\?[\s\S]*?\?>/g, "").replace(/<script>[\s\S]*?<\/script>/g, "");
const css = [
	fs.readFileSync(path.join(__dirname, "fixtures/dynamix/layout.css"), "utf8"),
	...[".colors", "", ".overrides", ".responsive"].map((name) => read(`skins/Narrow/styles/community.applications${name}.css`)),
].join("\n");
const page = `<!DOCTYPE html><html class="Theme--responsive"><head><style>${css}</style><script>
function $(target) {
	const all = [...document.querySelectorAll(target)];
	const chain = (run) => (...args) => { all.forEach((element) => run(element, ...args)); return result; };
	const result = {
		...all,
		length: all.length,
		hasClass: (name) => all.some((element) => element.classList.contains(name)),
		css: chain((element, name, value) => element.style.setProperty(name, value)),
		addClass: chain((element, names) => element.classList.add(...names.split(" "))),
		removeClass: chain((element, names) => element.classList.remove(...names.split(" "))),
		scrollTop: chain((element, top) => { element.scrollTop = top; }),
	};
	return result;
}
function caHideUnselectedSubs() {}
function caFitBanner() {}
function caSyncSidenavBottomPadding() {}
${realFunction("javascript/helpers.js", "closeMenu")}
${realFunction("Apps.page", "showMenu")}
${realFunction("Apps.page", "slideInSidebar")}
</script></head><body><div id="header"></div><div id="menu"></div>${skin}<div id="footer"></div></body></html>`;

// Runs in the browser.
async function checks(html) {
	const results = [];
	for (const layout of ["nav-top", "sidebar"]) {
		for (const width of [1400, 390]) {
			let state = "";
			const check = (ok, what, seen) => results.push([!!ok, `${layout} at ${width}px, ${state}: ${what}`, seen]);
			const frame = document.createElement("iframe");
			frame.style.cssText = `width:${width}px;height:700px;border:0`;
			frame.srcdoc = html;
			const loaded = new Promise((resolve) => { frame.onload = resolve; });
			document.body.append(frame);
			await loaded;
			const win = frame.contentWindow;
			const doc = frame.contentDocument;
			doc.documentElement.classList.add(`Theme--${layout}`);
			const get = (selector) => doc.querySelector(selector);
			const style = (selector) => win.getComputedStyle(get(selector));
			// How long each property of an element is about to take, as in { opacity: 500 }.
			const moves = (selector) => Object.fromEntries(get(selector).getAnimations().map((item) =>
				[item.transitionProperty || item.animationName, item.effect.getComputedTiming().activeDuration]));
			const finish = () => doc.getAnimations().forEach((item) => item.finish());
			const same = (selector, property, blur, time) => {
				const [one, two] = [moves(selector)[property], moves(blur).opacity];
				check(one === time && two === time, `${selector} and the blur both take ${time}ms`, `${one} and ${two}`);
			};
			const blur = ".ca_modal_overlay";
			finish();

			state = "first sidebar opens";
			win.slideInSidebar();
			check(style(".sidenav").transform !== "matrix(1, 0, 0, 1, 0, 0)", "the sidebar starts off screen", style(".sidenav").transform);
			same(".sidenav", "transform", blur, 500);
			finish();
			state = "first sidebar closes";
			get(".sidenav").classList.replace("sidenavShow", "sidenavHide");
			check(style(".sidebar").display !== "none", "the sidebar stays for the slide out", style(".sidebar").display);
			same(".sidenav", "transform", blur, 500);
			finish();

			if (width < 768) {
				const parts = [".mobileMenu", ".menuItems", ".closeMenuButton"];
				const lefts = () => parts.map((part) => get(part).getBoundingClientRect().left);
				state = "menu opens";
				win.showMenu();
				same(".mobileMenu", "margin-left", blur, 500);
				const start = lefts();
				finish();
				const open = lefts();
				const travel = open.map((left, index) => Math.round(left - start[index]));
				check(travel[0] > 150 && travel.every((far) => far === travel[0]), "the menu and its button slide in together", travel.join());
				const top = style(blur).top;
				state = "menu closes";
				win.closeMenu();
				same(".mobileMenu", "margin-left", blur, 500);
				check(parts.every((part) => style(part).visibility === "visible" && style(part).display !== "none"), "the menu stays for the slide out");
				check(style(blur).top === top, "the blur does not jump over the Unraid header", `${top} to ${style(blur).top}`);
				check(!doc.elementFromPoint(30, 400).closest(".mobileMenu"), "a click goes to the page, not to the leaving menu");
				finish();
				check(parts.every((part) => style(part).visibility === "hidden"), "the menu is gone after the slide out");

				state = "search opens";
				doc.body.classList.add("ca_searchModalOpen");
				same("#searchFilter", "caFadeIn", blur, 500);
				finish();
				doc.body.classList.remove("ca_searchModalOpen");
				finish();
			}

			state = "photo popup";
			doc.body.insertAdjacentHTML("beforeend", "<div class='mfp-bg mfp-fade'></div><div class='mfp-wrap mfp-fade'><div class='mfp-content'></div></div>");
			style(".mfp-bg").opacity;
			for (const name of ["mfp-ready", "mfp-removing"]) {
				doc.querySelectorAll(".mfp-bg, .mfp-wrap").forEach((element) => element.classList.add(name));
				same(".mfp-content", "opacity", ".mfp-bg", 500);
				finish();
			}
			doc.querySelectorAll(".mfp-bg, .mfp-wrap").forEach((element) => element.remove());

			// SweetAlert fades by script over 0.1s. Only the pop of an opening dialog is longer.
			state = "dialog";
			doc.body.insertAdjacentHTML("beforeend", "<div class='sweet-overlay' style='opacity:0'></div><div class='sweet-alert' data-animation='pop'></div>");
			const dialog = get(".sweet-alert");
			const fade = (opacity) => {
				style(".sweet-overlay").opacity;
				get(".sweet-overlay").style.opacity = opacity;
				const time = moves(".sweet-overlay").opacity || 0;
				finish();
				return time;
			};
			dialog.classList.add("showSweetAlert");
			const pop = fade(1);
			check(pop === 200, "the blur takes the rest of the 0.3s pop", pop);
			dialog.classList.replace("showSweetAlert", "hideSweetAlert");
			const out = fade(0);
			check(out === 0, "the blur leaves with the dialog", out);
			dialog.dataset.animation = "none";
			dialog.classList.replace("hideSweetAlert", "showSweetAlert");
			const plain = fade(1);
			check(plain === 0, "the blur comes with a dialog that does not pop", plain);
			dialog.classList.remove("showSweetAlert");
			finish();

			state = "sidebar closes along with a dialog";
			get(".sweet-overlay").style.display = "block";
			win.slideInSidebar();
			finish();
			get(".sidenav").classList.replace("sidenavShow", "sidenavHide");
			same(".sidenav", "transform", blur, 500);
			finish();

			state = "log popup";
			dialog.innerHTML = "<p><pre id='swaltext'></pre></p>";
			dialog.classList.add("nchan", "showSweetAlert");
			check(moves(blur).opacity === 100, "the blur fades in over 100ms", moves(blur).opacity);
			finish();
			// The Dismiss button takes nchan off first.
			dialog.classList.remove("nchan");
			dialog.classList.replace("showSweetAlert", "hideSweetAlert");
			check(moves(blur).opacity === 100, "the blur fades out over 100ms", moves(blur).opacity);
			finish();
			get(".sweet-overlay").style.display = "none";

			state = "reload notice";
			get(".ca_bottomBanner").classList.remove("ca_hide");
			get("#caViewportBlocker").classList.add("caReloadBlur");
			get("#caViewportBlocker").classList.remove("ca_hide");
			const [notice, haze] = [moves(".ca_bottomBanner").caFadeIn, moves("#caViewportBlocker").caFadeIn];
			check(notice === 500 && haze === 500, "the notice and its blur fade in together", `${notice} and ${haze}`);
			frame.remove();
		}
	}
	return results;
}

const harness = `<!DOCTYPE html><meta charset="utf-8"><body><script>
const html = decodeURIComponent("${encodeURIComponent(page)}");
(${checks})(html).catch((error) => [[false, String(error.stack)]]).then((result) => {
	document.body.innerHTML = "";
	document.body.id = "done";
	document.body.textContent = encodeURIComponent(JSON.stringify(result));
});
</script></body>`;
const work = fs.mkdtempSync(path.join(os.tmpdir(), "ca-slide-"));
try {
	const file = path.join(work, "slide.html");
	fs.writeFileSync(file, harness);
	say(`▶ Starting Chrome: ${chrome}`);
	const run = spawnSync(chrome, [
		"--headless=new", "--disable-gpu", "--no-first-run", "--disable-extensions", "--disable-background-networking",
		// The GitHub runner cannot start the Chrome sandbox. The page is our own file.
		...(process.env.CI ? ["--no-sandbox"] : []),
		`--user-data-dir=${path.join(work, "profile")}`, "--window-size=1500,900", "--virtual-time-budget=30000",
		"--dump-dom", pathToFileURL(file).href,
	], { encoding: "utf8", timeout: 60000, maxBuffer: 16 * 1024 * 1024 });
	const output = (run.stdout || "").match(/<body id="done">([^<]*)<\/body>/);
	assert.ok(output, `Chrome finishes ${run.error || ""} ${output ? "" : (run.stderr || "").slice(-2000)}`);
	const results = JSON.parse(decodeURIComponent(output[1]));
	const failures = results.filter(([ok]) => !ok).map(([, what, seen]) => `${what} (${seen})`);
	results.forEach(([ok, what, seen]) => report(ok, ok ? what : `${what} (${seen})`));
	assert.ok(results.length && !failures.length, `all ${results.length} checks pass\n${failures.join("\n")}`);
} finally {
	fs.rmSync(work, { recursive: true, force: true, maxRetries: 5 });
}

// Firefox accepts allow-discrete but does not run it on display, so the menu would vanish there.
assert.ok(!/allow-discrete/.test(css), "no slide depends on allow-discrete");

// Magnific Popup removes a closed popup after removalDelay, so a shorter one cuts off the fade.
const popups = read("Apps.page").split(/mainClass: */).slice(1).map((part) => part.slice(0, 60).split("\n")[0]);
const delays = read("Apps.page").match(/removalDelay: \d+/g) || [];
assert.ok(popups.length && popups.every((name) => name.includes("mfp-fade")), "every popup in Apps.page fades");
assert.ok(delays.length === popups.length && delays.every((delay) => delay === "removalDelay: 500"), "every popup stays for its 500ms fade out");
