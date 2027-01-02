/* Show More of a Home row asks for one list. A category asks for its sections, with the official apps first. */
const { assert } = require('./chatty.cjs');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const root = path.join(__dirname, '../source/community.applications/usr/local/emhttp/plugins/community.applications');
const page = fs.readFileSync(path.join(root, 'Apps.page'), 'utf8');
const handlers = fs.readFileSync(path.join(root, 'javascript/clickHandlers.js'), 'utf8');
const sources = [
	page.match(/^function changeCategory\([\s\S]*?^\}/m),
	page.match(/^function getContent\([\s\S]*?^\}/m),
	handlers.match(/^\tfunction caOpenHomeSection\([\s\S]*?^\t\}/m),
];
assert.ok(sources.every(Boolean), 'the functions exist');

const posts = [];
const element = new Proxy(function() {}, {
	get(target, name) {
		if (name === 'attr') return () => 'plugins:';
		if (name === 'val' || name === 'text') return () => '';
		return () => element;
	},
});
const $ = () => element;
$.find = () => [];
$.trim = (text) => text.trim();
const context = {
	$, data: { listRequest: 1, searchEpoch: 1 }, window: {}, inlineSearchAwesomplete: null,
	post(options, done) {
		posts.push(options);
		if (options.action === 'changeSortOrder') done({});
		return { fail() {} };
	},
};
for (const name of ['caLeaveDockerMode', 'getMaxPerPage', 'enableSearch', 'caRefreshSortMenu', 'cssVar', 'hideMultiInstall', 'caForgetSuggestions',
	'caInlineSearchResetState', 'caSyncSearchFilterCollapsed', 'caSyncHomeSearchSubtitle', 'scrollToTop']) context[name] = () => {};
vm.runInNewContext(sources.map((source) => source[0].replace(/<\?=tr\("([^"]*)"\);?\?>/g, '$1')).join('\n'), context);

context.caOpenHomeSection('Most Popular Plugins', 'plugins:', 'previousMonthDownloads', 'Down');
assert.equal(posts.map((post) => post.action).join(), 'changeSortOrder,get_content', 'Show More sets the order of its row, then asks for the list');
assert.equal(posts[1].category, 'plugins:', 'Show More asks for the category of its row');
assert.equal(posts[1].homeSection, true, 'Show More asks for one list');

context.changeCategory({}, false);
assert.equal(posts[2].category, 'plugins:', 'a menu click asks for the same category');
assert.equal(posts[2].homeSection, false, 'a menu click asks for the sections');
