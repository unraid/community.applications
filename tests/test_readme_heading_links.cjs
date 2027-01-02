// Links from one part of a sidebar README to another scroll to the heading.
const { assert, test } = require('./chatty.cjs');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const source = fs.readFileSync(path.join(__dirname,
	'../source/community.applications/usr/local/emhttp/plugins/community.applications/javascript/helpers.js'), 'utf8');
const functions = ['caLinkReadmeHeadings', 'caScrollToReadmeHeading', 'caSidebarVisibleTop'].map(name => {
	const found = source.match(new RegExp(`^function ${name}\\([\\s\\S]*?^\\}`, 'm'));
	assert.ok(found, `${name} exists`);
	return found[0];
});
const page = 'https://github.com/o/r/blob/main/README.md';

// The doubles hold headings and links; they do not validate jQuery or the DOM.
function load(headingTexts, hrefs, { collapsed = false } = {}) {
	const state = { opened: 0, order: [] };
	const headings = headingTexts.map((text, index) => ({ text, getBoundingClientRect: () => ({ top: 1000 + index * 100 }) }));
	const links = hrefs.map(href => ({ attrs: { href, target: '_blank', rel: 'noopener noreferrer' } }));
	const sidenav = { scrollTop: 500, getBoundingClientRect: () => ({ top: 0 }) };
	const each = list => ({ each(fn) { list.forEach(item => fn.call(item)); } });
	const body = { find: selector => each(selector === 'a[href]' ? links : headings) };
	const content = {
		hasClass: name => name === 'readmore-js-collapsed' && collapsed,
		promise: () => ({ done(fn) { state.order.push('wait'); fn(); } }),
	};
	const section = {
		find: () => body,
		closest: () => [sidenav],
		children: selector => {
			const parts = {
				'.caReadmoreContent': content,
				'.popupSectionHeader': { outerHeight: () => 40 },
				'.readmore-js-toggle': { first: () => ({ trigger() { state.opened++; state.order.push('open'); } }) },
			};
			if (!parts[selector]) throw new Error(`the section has no ${selector}`);
			return parts[selector];
		},
	};
	function $(target) {
		if (target === '.popupCloseArea:visible') return [{ getBoundingClientRect: () => ({ bottom: 50 }) }];
		if (typeof target === 'string') return { attr: () => target.match(/href='([^']*)'/)[1] };
		return {
			text: () => target.text,
			contents: () => 'text',
			replaceWith() { target.plain = true; },
			attr: name => target.attrs[name],
			removeAttr(names) { names.split(' ').forEach(name => delete target.attrs[name]); return this; },
			on(event, fn) { assert.equal(event, 'click', 'the link only listens for clicks'); target.click = fn; },
		};
	}
	const context = { $, caResolveReadmeUrls: (html, from) => from === 'source' ? `<a href='${page}#'></a>` : html };
	vm.runInNewContext(functions.join('\n'), context);
	context.caLinkReadmeHeadings(section, 'source');
	return { links, sidenav, state };
}
// Which heading a link scrolls to: 50 for the top bar, 40 for the button row, 10 for a gap.
const target = (headings, name) => {
	const { links: [link], sidenav } = load(headings, [`${page}#${name}`]);
	if (!link.click) return null;
	link.click();
	return (sidenav.scrollTop - 500 - 1000 + 50 + 40 + 10) / 100;
};

test('links find headings by the names GitHub gives them', () => {
	for (const [headings, name, expected] of [
		[['Intro', '9. Read CA\'s Install Logs'], '9-read-cas-install-logs', 1],
		[['Setup & use'], 'setup--use', 0],
		[['snake_case name'], 'snake_case-name', 0],
		[['Setup', 'Setup', 'Setup'], 'setup-2', 2],
		[['Setup', 'Setup 1', 'Setup'], 'setup-2', 2],
		[['\u{1F680} Start'], '-start', 0],
		[['\u2699\uFE0F Setup'], '%EF%B8%8F-setup', 0],
		[['Picture first'], '-picture-first', 0],
		[['Setup', ' Setup', 'Setup'], '-setup', 1],
		[['Setup', ' Setup', 'Setup'], 'setup-1', 2],
		[['Français'], 'fran%C3%A7ais', 0],
		[['Setup'], 'Setup', 0],
		[['100% free'], '100%-free', null],
		[['Setup'], 'constructor', null],
	]) assert.equal(target(headings, name), expected, `#${name} goes to ${expected === null ? 'no heading' : `heading ${expected + 1}`} of ${headings.join(' / ')}`);
});

test('a link to a heading no longer opens GitHub', () => {
	const { links: [link] } = load(['Setup'], [`${page}#setup`]);
	assert.deepEqual(link.attrs, {}, 'the address and the new tab are gone');
});

test('a link to something that is not in the sidebar becomes plain text', () => {
	const { links: [link] } = load(['Setup'], [`${page}#missing`]);
	assert.equal(link.plain, true, 'only the text of the link is left');
});

test('links to other pages are left alone', () => {
	const hrefs = [page, 'https://github.com/o/r/blob/main/OTHER.md#setup', 'https://example.com/#setup'];
	load(['Setup'], hrefs).links.forEach((link, index) => {
		assert.equal(link.attrs.href, hrefs[index], `${hrefs[index]} keeps its address`);
		assert.ok(!link.click && !link.plain, `${hrefs[index]} stays a normal link`);
	});
});

test('a collapsed README opens before it scrolls', () => {
	const { links: [link], state } = load(['Setup'], [`${page}#setup`], { collapsed: true });
	link.click();
	assert.deepEqual(state.order, ['open', 'wait'], 'it opens, then waits for the animation');
	const open = load(['Setup'], [`${page}#setup`]);
	open.links[0].click();
	assert.equal(open.state.opened, 0, 'an open README is not toggled');
});
