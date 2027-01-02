/* The text on every badge of an app card must be readable in all four Unraid themes.
   The colors come from CA's own stylesheets. legacy-colors.css has a copy of Unraid's theme
   colors, so it stands in for the theme files of newer Unraid versions. */
const { assert, test } = require('./chatty.cjs');
const fs = require('node:fs');
const path = require('node:path');

const skin = path.join(__dirname, '../source/community.applications/usr/local/emhttp/plugins/community.applications/skins/Narrow');
const readRules = name => [...fs.readFileSync(path.join(skin, 'styles', `community.applications.${name}`), 'utf8')
	.replace(/\/\*[\s\S]*?\*\//g, '')
	.matchAll(/([^{};]+)\{([^{}]*)\}/g)]
	.map(([, selector, body]) => ({
		selectors: selector.split(',').map(part => part.trim()),
		values: body.split(';').map(line => line.match(/^\s*([\w-]+)\s*:\s*([\s\S]+?)\s*$/)).filter(Boolean).map(([, key, value]) => [key, value]),
	}));
const colors = readRules('colors.css');
const legacy = readRules('legacy-colors.css');
// In the order the page loads them.
const styles = [...readRules('css'), ...readRules('overrides.css'), ...readRules('responsive.css'), ...legacy];
const valuesOf = (rules, ...selectors) => Object.fromEntries(
	rules.filter(rule => rule.selectors.some(selector => selectors.includes(selector))).flatMap(rule => rule.values));

/** Red, green and blue of a color, with its variables filled in. */
function rgb(value, variables) {
	for (let i = 0; /var\(/.test(value) && i < 20; i++) {
		value = value.replace(/var\((--[\w-]+)(?:,[^()]*)?\)/g, (_, name) => variables[name] ?? `missing ${name}`);
	}
	const mix = value.match(/^color-mix\(in srgb, (#\w{6}) calc\(([01]) \* 100%\), (#\w{6})\)$/);
	const hex = (mix ? mix[mix[2] === '1' ? 1 : 3] : value).match(/^#(\w\w)(\w\w)(\w\w)$/);
	if (!hex) throw new Error(`cannot read the color "${value}"`);
	return hex.slice(1).map(part => parseInt(part, 16));
}
/** WCAG contrast ratio: 1 is invisible, 21 is black on white. */
function contrast(first, second) {
	const [light, dark] = [first, second].map(color => color
		.map(part => part / 255)
		.map(part => part <= 0.04045 ? part / 12.92 : ((part + 0.055) / 1.055) ** 2.4)
		.reduce((sum, part, i) => sum + part * [0.2126, 0.7152, 0.0722][i], 0))
		.sort((a, b) => b - a);
	return (light + 0.05) / (dark + 0.05);
}

const php = fs.readFileSync(path.join(skin, 'skin_helpers.php'), 'utf8');
const badges = [...new Set([...php.matchAll(/<div class='(\w+CardBackground)'[^>]*><div class='installedCardText/g)].map(match => match[1]))];

test('only the rule of a badge sets its colors, with variables that every Unraid version has', () => {
	assert.ok(badges.length >= 9, 'the badges are found in skin_helpers.php');
	const parts = new RegExp(`\\.(${[...badges, 'cardFlagStack', 'sidebarFlagStack', 'installedCardText'].join('|')})\\b`);
	const other = styles.filter(rule => rule.values.some(([key]) => /^(color|background(-color)?)$/.test(key)))
		.flatMap(rule => rule.selectors)
		.filter(selector => parts.test(selector) && ![...badges, 'installedCardText'].some(name => selector === `.${name}`));
	assert.deepEqual(other, [], 'no other selector sets the colors of a badge or its text');
	assert.equal(valuesOf(styles, '.installedCardText').color, 'inherit', 'the text inside takes the color of its badge');

	const used = new Set();
	const collect = value => {
		for (const [, name] of (value || '').matchAll(/var\((--[\w-]+)/g)) {
			if (used.has(name)) continue;
			used.add(name);
			collect(valuesOf(colors, ':root')[name]);
		}
	};
	for (const badge of badges) {
		const rule = valuesOf(styles, `.${badge}`);
		assert.equal(rule.background, undefined, `${badge} sets background-color, the property that the contrast checks read`);
		collect(rule.color);
		collect(rule['background-color']);
	}
	// Unraid 7.2 and newer do not load legacy-colors.css, and older versions do not load responsive.css.
	const redefined = styles.flatMap(rule => rule.values).map(([key]) => key).filter(key => key.startsWith('--ca-') && used.has(key));
	assert.deepEqual(redefined, [], 'the CA colors of the badges are set only in colors.css, which every version loads');
});

for (const theme of ['black', 'white', 'gray', 'azure']) {
	test(`every badge is readable in the ${theme} theme`, () => {
		const variables = { ...valuesOf(colors, ':root'), ...valuesOf(legacy, '.Theme--legacyOS', `.Theme--legacyOS.Theme--${theme}`) };
		assert.ok(variables['--text-color'], `the colors of the ${theme} theme are found`);
		for (const badge of badges) {
			const { color, 'background-color': background } = valuesOf(styles, `.${badge}`);
			// Unraid sets this flag to 1 for its dark themes. The Installed badge changes with it.
			for (const dark of ['0', '1']) {
				const all = { ...variables, '--theme-dark-mode': dark };
				const ratio = Number(contrast(rgb(color, all), rgb(background, all)).toFixed(2));
				assert.ok(ratio >= 4.5, `${badge} in ${theme}, dark mode ${dark}: contrast ${ratio} is at least 4.5`);
			}
		}
	});
}

test('orange buttons keep their dark text in the white theme', () => {
	// Making --ca-white-color itself white would also fix the badges, but white is hard to read on orange.
	const variables = { ...valuesOf(colors, ':root'), ...valuesOf(legacy, '.Theme--legacyOS', '.Theme--legacyOS.Theme--white') };
	const { color, background } = valuesOf(styles, '.popupStickyActions > .actionsInstall');
	const ratio = Number(contrast(rgb(color, variables), rgb(background, variables)).toFixed(2));
	assert.ok(ratio >= 4.5, `the Install button in white: contrast ${ratio} is at least 4.5`);
});
