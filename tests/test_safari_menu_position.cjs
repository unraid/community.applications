// Safari must place the Apps menu and cards below the search box in every layout (issue 300).
const assert = require("node:assert/strict");
const fs = require("node:fs");
const path = require("node:path");

const styles = path.join(__dirname, "../source/community.applications/usr/local/emhttp/plugins/community.applications/skins/Narrow/styles");
const SAFARI = "@supports (background: -webkit-named-image(i))";

// Flatten a stylesheet into rules, each with the at-rules around it.
function parse(css, context = []) {
	const rules = [];
	let start = 0;
	for (let i = 0; i < css.length; i++) {
		if (css[i] === ";") start = i + 1;
		if (css[i] !== "{") continue;
		const head = css.slice(start, i).trim().replace(/\s+/g, " ");
		let depth = 1;
		let end = i + 1;
		for (; depth; end++) {
			if (css[end] === "{") depth++;
			if (css[end] === "}") depth--;
		}
		const body = css.slice(i + 1, end - 1);
		if (/^@(media|supports|layer|scope|container)\b/.test(head)) {
			rules.push(...parse(body, [...context, head]));
		} else {
			// Drop nested rules, keep this rule's own declarations.
			const nested = body.search(/[^;{}]*\{/);
			const own = nested < 0 ? body : body.slice(0, nested);
			const declarations = Object.fromEntries([...own.matchAll(/([\w-]+)\s*:\s*([^;]+)/g)].map((m) => [m[1], m[2].trim()]));
			rules.push({ selectors: head.split(",").map((s) => s.trim()), declarations, context });
			if (nested >= 0) rules.push(...parse(body, context));
		}
		i = end - 1;
		start = end;
	}
	return rules;
}

const rules = fs.readdirSync(styles).filter((name) => name.endsWith(".css")).flatMap((name) => {
	const css = fs.readFileSync(path.join(styles, name), "utf8").replace(/\/\*[\s\S]*?\*\//g, "");
	return parse(css).map((rule) => ({ ...rule, name }));
});
const isSafari = (rule) => rule.context.includes(SAFARI);
const targets = (rule, element) => rule.selectors.some((s) => new RegExp(`\\${element}(\\.[\\w-]+)*$`).test(s));
const setting = (element, ...properties) => rules.filter((rule) => targets(rule, element) && properties.some((p) => p in rule.declarations));

// One shared top for every browser, and one Safari offset. Any other rule could bring the overlap back.
const tops = setting(".menuItems", "top", "inset");
assert.equal(tops.length, 1, `only the shared rule sets the menu top: ${JSON.stringify(tops)}`);
assert.ok(!isSafari(tops[0]) && tops[0].context.every((c) => !c.startsWith("@media")));
const margins = setting(".menuItems", "margin", "margin-top");
assert.equal(margins.length, 1, `only the Safari rule sets the menu margin: ${JSON.stringify(margins)}`);
assert.ok(isSafari(margins[0]));
const searchTops = setting(".searchAreaHolder", "top").filter(isSafari);
assert.equal(searchTops.length, 1);

// The cards area: the shared container top, plus what each layout adds to it.
const single = (found, what) => {
	assert.equal(found.length, 1, `one rule for ${what}: ${JSON.stringify(found)}`);
	return found[0].declarations;
};
const inSidebar = (rule) => rule.selectors.some((s) => s.startsWith(".Theme--sidebar"));
const areaTop = single(setting(".ca_display_area", "top"), "the cards container top").top;
const areaMargins = setting(".ca_display_area", "margin", "margin-top");
const areaMargin = single(areaMargins, "the cards container margin");
assert.ok(isSafari(areaMargins[0]) && areaMargins[0].selectors.every((s) => s.startsWith(".Theme--sidebar ")), "only the Safari sidebar layout moves the cards");
const sidebarCards = single(setting(".mainArea", "top").filter(inSidebar), "the sidebar cards top").top;

// The layout values, read from the 7.2+ stylesheet in cascade order.
function layoutVars(...wanted) {
	const vars = {};
	for (const [selector, media] of wanted) {
		for (const rule of rules) {
			const rootMedia = rule.context.filter((c) => c.startsWith("@media"));
			if (rule.name !== "community.applications.responsive.css" || !rule.selectors.includes(selector)) continue;
			if (media ? !rootMedia.includes(media) : rootMedia.length) continue;
			for (const [key, value] of Object.entries(rule.declarations)) {
				if (key.startsWith("--")) vars[key] = value;
			}
		}
	}
	return vars;
}

// Add up a calc() of px and rem lengths. The responsive UI uses 10px per rem.
function px(value, vars) {
	const terms = value.replace(/var\((--[\w-]+)\)/g, (_, name) => {
		assert.ok(name in vars, `${name} is defined`);
		return vars[name];
	}).replace(/^calc\((.*)\)$/, "$1").split("+");
	return terms.reduce((sum, term) => {
		const length = term.trim().match(/^([\d.]+)(px|rem)$/);
		assert.ok(length, `length ${term}`);
		return sum + length[1] * (length[2] === "rem" ? 10 : 1);
	}, 0);
}

const tablet = "@media (max-width: 1024px)";
const phone = "@media (max-width: 767px)";
const wholeWindow = ["body:has(.ca_useWholeDisplayWindow)"];
const root = [":root"];
const sidebar = [".Theme--sidebar"];
const layouts = {
	"top nav": [root],
	"top nav, whole window": [root, wholeWindow],
	"top nav, tablet": [root, [":root", tablet]],
	"top nav, phone": [root, [":root", tablet], [":root", phone]],
	"sidebar": [root, sidebar],
	"sidebar, whole window": [root, sidebar, wholeWindow],
	"sidebar, tablet": [root, [":root", tablet], sidebar],
	"sidebar, phone": [root, [":root", tablet], [":root", phone], sidebar, [".Theme--sidebar", phone]],
};
const searchBoxHeight = 30;
for (const [name, order] of Object.entries(layouts)) {
	const vars = layoutVars(...order);
	const menu = px(tops[0].declarations.top, vars) + px(margins[0].declarations["margin-top"], vars);
	const searchBottom = px(searchTops[0].declarations.top, vars) + searchBoxHeight;
	assert.ok(menu >= searchBottom, `${name}: menu at ${menu}px, search box ends at ${searchBottom}px`);
	assert.ok(menu - searchBottom <= 20, `${name}: ${menu - searchBottom}px gap above the menu`);
	let cards = px(areaTop, vars);
	if (name.startsWith("sidebar")) cards += px(areaMargin["margin-top"], vars) + px(sidebarCards, vars);
	assert.ok(cards >= searchBottom, `${name}: cards at ${cards}px, search box ends at ${searchBottom}px`);
	assert.ok(cards - searchBottom <= 20, `${name}: ${cards - searchBottom}px gap above the cards`);
}
console.log("Safari menu and cards position tests passed");
