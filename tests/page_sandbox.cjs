// Runs the JavaScript of CA without a browser. It loads helpers.js and the functions of Apps.page
// that a test asks for, with a small stand-in for jQuery that knows only what these need.
//
//   const {load, element} = require('./page_sandbox.cjs');
//   const page = load(['getSelectedApps'], {'.ca_multiselect': [element({attr: {...}})]});
//   page.getSelectedApps();
//
// page.requests has what was sent with post(), and page.answers says what each action answers.
const fs = require('node:fs');
const vm = require('node:vm');
const path = require('node:path');

const root = path.join(__dirname, '../source/community.applications/usr/local/emhttp/plugins/community.applications');
const helpers = fs.readFileSync(path.join(root, 'javascript/helpers.js'), 'utf8');
const appsPage = fs.readFileSync(path.join(root, 'Apps.page'), 'utf8');

// An element of the page.
function element({attr = {}, data = {}, classes = [], checked = false, visible = true, value = '', html = ''} = {}) {
	return {attr, data, classes: new Set(classes), checked, visible, value, html};
}

// The code of one function of Apps.page, with its translated texts filled in.
function pageFunction(name) {
	const found = appsPage.match(new RegExp(`^function ${name}\\([^]*?^}`, 'm'));
	if (!found) throw new Error(`Apps.page has no function ${name}`);
	return found[0]
		.replace(/<\?=?\s*(?:tr|_)\((["'])(.*?)\1\);?\s*\?>/g, '$2')
		.replace(/<\?=\$caPaths\['(.*?)'\]\?>/g, '{$1}');
}

function wrap(list) {
	const words = names => names.split(/\s+/).filter(Boolean);
	const each = callback => { list.forEach((item, index) => callback.call(item, index, item)); return query; };
	const query = {
		length: list.length,
		each,
		attr(name, value) { return value === undefined ? list[0]?.attr[name] : each((i, item) => { item.attr[name] = value; }); },
		data(name, value) { return value === undefined ? list[0]?.data[name] : each((i, item) => { item.data[name] = value; }); },
		prop(name, value) { return each((i, item) => { item[name] = value; }); },
		val(value) { return value === undefined ? list[0]?.value : each((i, item) => { item.value = value; }); },
		html(value) { return value === undefined ? list[0]?.html : each((i, item) => { item.html = value; }); },
		text(value) { return query.html(value); },
		show() { return each((i, item) => { item.visible = true; }); },
		hide() { return each((i, item) => { item.visible = false; }); },
		toggle(on) { return each((i, item) => { item.visible = on === undefined ? !item.visible : Boolean(on); }); },
		is(what) { return what === ':checked' ? Boolean(list[0]?.checked) : Boolean(list[0]?.visible); },
		hasClass(name) { return list.some(item => item.classes.has(name)); },
		addClass(names) { return each((i, item) => words(names).forEach(name => item.classes.add(name))); },
		removeClass(names) { return each((i, item) => words(names).forEach(name => item.classes.delete(name))); },
		toggleClass(names) { return each((i, item) => words(names).forEach(name => { if (!item.classes.delete(name)) item.classes.add(name); })); },
		css() { return query; }, blur() { return query; }, animate() { return query; }, trigger() { return query; },
	};
	return query;
}

// Load helpers.js and these functions. elements says what each selector finds.
function load(names, elements = {}, globals = {}) {
	const $ = what => typeof what === 'string'
		? wrap(what.split(',').flatMap(selector => elements[selector.trim()] ?? []))
		: wrap([what]);
	$.fn = {};
	$.each = (list, callback) => Array.from(list).forEach((item, index) => callback.call(item, index, item));
	$.inArray = (item, list) => list.indexOf(item);
	$.trim = text => String(text ?? '').trim();
	$.find = selector => elements[selector]?.[0] ?? element();
	const cookies = {};
	$.cookie = (name, value) => { if (value === undefined) return cookies[name]; cookies[name] = String(value); };
	$.removeCookie = name => { delete cookies[name]; };
	const page = {
		$, jQuery: $, cookies, elements,
		data: {}, requests: [], answers: {}, dialogs: [], timers: [], tasks: [], calls: [],
		console: {log() {}, warn() {}},
		setTimeout(callback, delay) { page.timers.push({callback, delay}); return page.timers.length; },
		clearTimeout() {},
		_: text => text,
		sprintf: (text, ...values) => text.replace(/%s/g, () => values.shift()),
		swal(options, callback) { page.dialogs.push({...options, answer: callback}); },
		navigator: {cookieEnabled: true},
		openDocker(...args) { page.tasks.push(['docker', ...args]); },
		ca_openPlugin(...args) { page.tasks.push(['plugin', ...args]); },
		URL,
	};
	page.swal.close = () => {};
	// Functions of the page that a test does not load only note that they were called.
	for (const name of ['updateDisplay', 'caSetDoneOverride', 'saveState', 'previousApps', 'closeSidebar', 'updateContent', 'hideSortIcons', 'addBannerWarning', 'removeBannerWarning']) {
		page[name] = (...args) => { page.calls.push([name, ...args]); };
	}
	Object.assign(page, globals);
	vm.createContext(page);
	vm.runInContext(helpers, page, {filename: 'helpers.js'});
	page.realPost = page.post;
	page.post = (options, callback) => { page.requests.push(options); callback?.(page.answers[options.action] ?? {}); };
	for (const name of names) vm.runInContext(pageFunction(name), page, {filename: `Apps.page ${name}`});
	return page;
}

// What the code in the sandbox makes has other prototypes, which deepEqual does not accept.
const plain = value => JSON.parse(JSON.stringify(value));
const runTimers = page => { for (const {callback} of page.timers.splice(0)) callback(); };

module.exports = {load, element, plain, runTimers};
