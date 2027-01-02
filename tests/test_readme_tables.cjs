// Lay out ReadMe tables in the sidebar in headless Chrome, with the table styles of
// Unraid before 7.2 and of 7.2. Checks the borders, the columns and the scrolling.
// Uses the installed Chrome. Set CHROME to its path if it is somewhere unusual.
const { assert, report, say } = require('./chatty.cjs');
const { spawnSync } = require("node:child_process");
const fs = require("node:fs");
const os = require("node:os");
const path = require("node:path");
const { pathToFileURL } = require("node:url");

const styles = path.join(__dirname, "../source/community.applications/usr/local/emhttp/plugins/community.applications/skins/Narrow/styles");
const css = (names) => names.map((name) => fs.readFileSync(path.join(styles, `community.applications${name}.css`), "utf8")).join("\n");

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

// The webGUI's own table styles. They hide borders and keep cells on one line.
const versions = {
	legacy: ["Theme--legacyOS Theme--nav-top", `html { font-size: 11px; }
		table { border-collapse: collapse; border-spacing: 0; border-style: hidden; margin: -30px 0 0 0; width: 100%; }
		table tbody td { line-height: 26px; height: 26px; white-space: nowrap; }
		${css([".colors", "", ".overrides", ".legacy-colors"])}`],
	7.2: ["Theme--nav-top", `html { font-size: 10px; }
		table:where(:not(.unapi *)) { border-collapse: collapse; border-spacing: 0; border-style: hidden; margin: 0; width: 100%; }
		table:where(:not(.unapi *)) tbody td { line-height: 2.6rem; height: 2.6rem; white-space: nowrap; }
		${css([".colors", "", ".overrides", ".responsive"])}`],
};
const table = (id, head, rows) => `<table id="${id}"><thead><tr>${head.map((cell) => `<th>${cell}</th>`).join("")}</tr></thead>
	<tbody>${rows.map((row) => `<tr>${row.map((cell) => `<td>${cell}</td>`).join("")}</tr>`).join("")}</tbody></table>`;
const long = "Browse by purpose, such as Backup, Downloaders, Game Servers, Media Applications, Media Servers, Network Services and Security. ".repeat(2);
const tables = [
	"<p>Text above</p>",
	table("areas", ["Area", "What it does"], [["<strong>Categories</strong>", long], ["<strong>All Apps</strong> and <strong>Repositories</strong>", long]]),
	table("settings", ["Variable", "What it does"], [["<code>TRANSMISSION_PASSWORD</code>", long], ["<code>TZ</code>", long]]),
	table("wide", Array.from({ length: 12 }, (_, i) => `Measurement${i}`), [Array.from({ length: 12 }, (_, i) => `Result${i}`)]),
].join("");
const pages = Object.entries(versions).map(([version, [root, sheet]]) => [version, `<!DOCTYPE html><html class="${root}"><head><style>:root { --text-color: rgb(242, 242, 242); } /* Every Unraid theme defines it. */
${sheet}
* { transition: none !important; animation: none !important; }</style></head><body>
<div class="sidebar"><div class="sidenav sidenavShow"><div id="sidenavContent"><div class="popup">
<div class="ReadmeSection popupDescription popup_readmore"><div class="ca_readme_body">${tables}</div></div>
</div></div></div></div></body></html>`]);

// Runs in the browser.
async function checks(pages) {
	const results = [];
	for (const [version, html] of pages) {
		for (const width of [1400, 500]) {
			const frame = document.createElement("iframe");
			frame.style.cssText = `width:${width}px;height:900px;border:0`;
			frame.srcdoc = html;
			const loaded = new Promise((resolve) => { frame.onload = resolve; });
			document.body.append(frame);
			await loaded;
			const doc = frame.contentDocument;
			const check = (ok, message) => results.push([!!ok, `${version} at ${width}px`, message]);
			const section = doc.querySelector(".ReadmeSection");
			check(section.clientWidth > 200, `the ReadMe is laid out (${section.clientWidth}px wide)`);
			check(section.scrollWidth <= section.clientWidth, "the tables do not make the ReadMe wider than the sidebar");
			check(doc.getElementById("areas").getBoundingClientRect().top >= doc.querySelector(".ca_readme_body p").getBoundingClientRect().bottom, "a table does not cover the text above it");
			for (const table of doc.querySelectorAll("table")) {
				const bare = [...table.querySelectorAll("th, td")].filter((cell) => {
					const style = frame.contentWindow.getComputedStyle(cell);
					return ["Top", "Right", "Bottom", "Left"].some((side) => style[`border${side}Style`] !== "solid" || !parseFloat(style[`border${side}Width`]));
				});
				check(!bare.length, `every cell of the ${table.id} table has a border on all sides`);
				// A word that is on more than one line has been split.
				const split = [];
				const walker = doc.createTreeWalker(table, NodeFilter.SHOW_TEXT);
				while (walker.nextNode()) {
					for (const word of walker.currentNode.data.matchAll(/\S+/g)) {
						const range = doc.createRange();
						range.setStart(walker.currentNode, word.index);
						range.setEnd(walker.currentNode, word.index + word[0].length);
						if (new Set([...range.getClientRects()].map((box) => Math.round(box.top))).size > 1) split.push(word[0]);
					}
				}
				check(!split.length, `no word of the ${table.id} table is split ${split.length ? `(${[...new Set(split)].slice(0, 5).join(", ")})` : ""}`);
			}
			const wide = doc.getElementById("wide");
			check(wide.scrollWidth > wide.clientWidth && frame.contentWindow.getComputedStyle(wide).overflowX === "auto", "a table that is too wide scrolls on its own");
			frame.remove();
		}
	}
	return results;
}

const harness = `<!DOCTYPE html><meta charset="utf-8"><body><script>
const pages = JSON.parse(decodeURIComponent("${encodeURIComponent(JSON.stringify(pages))}"));
(${checks})(pages).catch((error) => [[false, "browser", String(error.stack)]]).then((results) => {
	document.body.innerHTML = "";
	document.body.id = "done";
	document.body.textContent = encodeURIComponent(JSON.stringify(results));
});
</script></body>`;
const work = fs.mkdtempSync(path.join(os.tmpdir(), "ca-readme-tables-"));
try {
	const file = path.join(work, "layout.html");
	fs.writeFileSync(file, harness);
	say(`▶ Starting Chrome to measure the tables: ${chrome}`);
	const run = spawnSync(chrome, [
		"--headless=new", "--disable-gpu", "--no-first-run", "--disable-extensions", "--disable-background-networking",
		// The GitHub runner cannot start the Chrome sandbox. The page is our own file.
		...(process.env.CI ? ["--no-sandbox"] : []),
		`--user-data-dir=${path.join(work, "profile")}`, "--window-size=1500,950", "--virtual-time-budget=20000",
		"--dump-dom", pathToFileURL(file).href,
	], { encoding: "utf8", timeout: 60000, maxBuffer: 64 * 1024 * 1024 });
	const output = (run.stdout || "").match(/<body id="done">([^<]*)<\/body>/);
	assert.ok(output, `Chrome finishes measuring the tables ${run.error || ""} ${output ? "" : (run.stderr || "").slice(-2000)}`);
	const results = JSON.parse(decodeURIComponent(output[1]));
	let place = "";
	for (const [ok, where, message] of results) {
		if (where !== place) say(`\n▶ Tables in Chrome: ${where}`);
		place = where;
		report(ok, message);
	}
	const failures = results.filter(([ok]) => !ok);
	assert.ok(!failures.length, `all ${results.length} table checks pass ${failures.length ? `(${failures.length} failed)` : ""}`);
	assert.equal(results.length, 40, "all 40 table checks run");
} finally {
	fs.rmSync(work, { recursive: true, force: true, maxRetries: 5 });
}
