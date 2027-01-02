// Lay out real cards and sidebar badges in headless Chrome. Badges may not cover the app icon
// or the Spotlight logo, and showing a badge may not move the buttons below it.
// A click close to a checkbox ticks it.
// Uses the installed Chrome. Set CHROME to its path if it is somewhere unusual.
const { assert, report } = require('./chatty.cjs');
const { spawnSync } = require('node:child_process');
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');
const { pathToFileURL } = require('node:url');

const chrome = [
	process.env.CHROME,
	'/Applications/Google Chrome.app/Contents/MacOS/Google Chrome',
	'/usr/bin/google-chrome',
	'/usr/bin/google-chrome-stable',
	'/usr/bin/chromium',
	'/usr/bin/chromium-browser',
].find((file) => file && fs.existsSync(file));
// A test that did not run is not a pass.
assert.ok(chrome, 'Chrome is installed, or CHROME is set to its path');

const php = spawnSync('php', ['-d', 'short_open_tag=1', path.join(__dirname, 'fixtures/cards.php')], { encoding: 'utf8' });
assert.equal(php.status, 0, `the real cards are rendered ${php.stderr || ''}`);
const { cards, ticks, sidebars } = JSON.parse(php.stdout);
const styles = path.join(__dirname, '../source/community.applications/usr/local/emhttp/plugins/community.applications/skins/Narrow/styles');
const css = [
	path.join(__dirname, 'fixtures/dynamix/layout.css'),
	...['colors.css', 'css', 'overrides.css', 'responsive.css'].map((name) => path.join(styles, `community.applications.${name}`)),
].map((file) => fs.readFileSync(file, 'utf8')).join('\n');
const plugin = path.join(styles, '../../..');
const orphanBox = fs.readFileSync(path.join(plugin, 'include/orphaned_images.php'), 'utf8').match(/"(<[^"\n]*class='caOrphanSelect'[^"\n]*)"/)[1];
ticks.orphan = `<div class="caOrphans"><div class="caOrphan">${orphanBox}<img class="caOrphanIcon"><div class="caOrphanText">Image</div></div></div>`;
// The clicks that the click handler of a card has to ignore.
const ignored = fs.readFileSync(path.join(plugin, 'javascript/clickHandlers.js'), 'utf8').match(/"click", "([^"]*)", function\(\) \{\s*data\.actions = true;/)[1];

// Runs in the browser.
function checks(ignored) {
	const results = [];
	const check = (ok, name) => results.push([Boolean(ok), name]);
	const box = (element) => element.getBoundingClientRect();
	const overlap = (a, b) => a.left < b.right - 0.5 && b.left < a.right - 0.5 && a.top < b.bottom - 0.5 && b.top < a.bottom - 0.5;
	for (const font of [56.25, 62.5, 68.75]) {
		document.documentElement.style.fontSize = `${font}%`;
		const rem = parseFloat(getComputedStyle(document.documentElement).fontSize);
		const logoTop = {};
		for (const holder of document.querySelectorAll('[data-card]')) {
			const name = holder.dataset.card;
			const where = `font ${font}%, ${name}:`;
			const card = box(holder.querySelector('.ca_holder'));
			const badges = [...holder.querySelectorAll('.cardFlagStack > div')].filter((badge) => badge.offsetHeight);
			const rows = new Set(badges.map((badge) => Math.round(box(badge).top))).size;
			const logo = box(holder.querySelector('.homespotlightIconArea'));
			const icon = box(holder.querySelector('.ca_iconArea img'));
			logoTop[name] = (logo.top - card.top) / rem;
			check(rows === { 'no badges': 0, 'two rows': 2 }[name] || (name === 'four rows' && rows >= 3), `${where} the badges take ${rows} rows`);
			check(icon.width > 7 * rem, `${where} the icon has its size`);
			check(!badges.some((badge) => overlap(box(badge), logo)), `${where} no badge covers the Spotlight logo`);
			check(!badges.some((badge) => overlap(box(badge), icon)), `${where} no badge covers the app icon`);
			check(!overlap(logo, box(holder.querySelector('.cardDescription'))), `${where} the logo is clear of the description`);
			check(!overlap(logo, box(holder.querySelector('.infoButton'))), `${where} the logo is clear of the buttons`);
		}
		for (const holder of document.querySelectorAll('[data-tick]')) {
			const where = `font ${font}%, ${holder.dataset.tick} checkbox:`;
			holder.scrollIntoView();
			const input = holder.querySelector('input');
			const around = box(input);
			const middle = [around.left + around.width / 2, around.top + around.height / 2];
			const reach = around.width / 2 + 0.75 * rem;
			for (const [side, x, y] of [['left', -1, 0], ['right', 1, 0], ['above', 0, -1], ['below', 0, 1]]) {
				const before = input.checked;
				const target = document.elementFromPoint(middle[0] + x * reach, middle[1] + y * reach);
				if (target) target.click();
				check(input.checked !== before, `${where} a click 0.75rem ${side} of it ticks or unticks it`);
			}
			const label = input.closest('label');
			if (label) {
				check(label.matches(ignored) === Boolean(holder.querySelector('.ca_holder')), `${where} only a click on a card is kept from opening the card`);
				const next = label.nextElementSibling || label.previousElementSibling;
				const places = () => [input, next].map((element) => `${box(element).left},${box(element).top}`).join(' ');
				const wrapped = places();
				label.replaceWith(input);
				check(places() === wrapped, `${where} it and its neighbour are where they are without the label`);
				input.replaceWith(label);
				label.append(input);
			}
		}
		check(Math.abs(logoTop['no badges'] - logoTop['two rows']) < 0.05, `font ${font}%: two rows of badges do not move the logo`);
		check(logoTop['four rows'] > logoTop['two rows'] + 1, `font ${font}%: more rows move the logo down`);
		const [hidden, shown] = ['hidden', 'shown'].map((name) => {
			const row = document.querySelector(`[data-sidebar=${name}]`);
			return box(row.lastElementChild).top - box(row).top;
		});
		check(Math.abs(hidden - shown) < 0.5, `font ${font}%: pinning does not move the buttons of the sidebar`);
	}
	const badge = document.querySelector('[data-sidebar=shown] .pinnedCardBackground');
	badge.scrollIntoView();
	const { left, top, width, height } = box(badge);
	const found = document.elementFromPoint(left + width / 2, top + height / 2);
	check(found && found.closest('[title]') && badge.contains(found), 'the pointer reaches the Pinned badge, so its tooltip shows');
	return results;
}

const page = `<!DOCTYPE html><html class="Theme--responsive"><head><style>${css}
* { transition: none !important; animation: none !important; } .ca_holder { float: none !important; content-visibility: visible !important; }
body { overflow: auto !important; }</style></head><body>
${Object.entries(cards).map(([name, html]) => `<div data-card="${name}">${html}</div>`).join('\n')}
${Object.entries(ticks).map(([name, html]) => `<div class="mainArea" style="position:static;height:auto" data-tick="${name}">${html}</div>`).join('\n')}
${Object.entries(sidebars).map(([name, html]) => `<div data-sidebar="${name}" style="display:flow-root;width:600px">${html}<div>Pin</div></div>`).join('\n')}
<script>
let results;
try { results = (${checks})(${JSON.stringify(ignored)}); } catch (error) { results = [[false, String(error.stack)]]; }
document.body.innerHTML = '';
document.body.id = 'done';
document.body.textContent = encodeURIComponent(JSON.stringify(results));
</script></body></html>`;

const work = fs.mkdtempSync(path.join(os.tmpdir(), 'ca-corner-'));
try {
	const file = path.join(work, 'cards.html');
	fs.writeFileSync(file, page);
	const run = spawnSync(chrome, [
		'--headless=new', '--disable-gpu', '--no-first-run', '--disable-extensions', '--disable-background-networking',
		// The GitHub runner cannot start the Chrome sandbox. The page is our own file.
		...(process.env.CI ? ['--no-sandbox'] : []),
		`--user-data-dir=${path.join(work, 'profile')}`, '--window-size=1500,950', '--dump-dom', pathToFileURL(file).href,
	], { encoding: 'utf8', timeout: 60000, maxBuffer: 64 * 1024 * 1024 });
	const output = (run.stdout || '').match(/<body id="done"[^>]*>([^<]*)<\/body>/);
	assert.ok(output, `Chrome finishes measuring the cards ${run.error || ''} ${output ? '' : (run.stderr || '').slice(-2000)}`);
	const results = JSON.parse(decodeURIComponent(output[1]));
	for (const [ok, name] of results) report(ok, name);
	assert.ok(results.length > 60, `more than 60 checks run (${results.length} did)`);
	assert.ok(results.every(([ok]) => ok), 'every check passes');
} finally {
	fs.rmSync(work, { recursive: true, force: true, maxRetries: 5 });
}
