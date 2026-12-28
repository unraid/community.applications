/* A failed request shows the reload countdown only when the server raised the memory
   limit. Any other failure shows the error banner, which hides CA until Ignore. */
const { assert } = require('./chatty.cjs');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const plugin = path.join(__dirname, '../source/community.applications/usr/local/emhttp/plugins/community.applications');
const read = name => fs.readFileSync(path.join(plugin, name), 'utf8');
const helpers = read('javascript/helpers.js');
const clicks = read('javascript/clickHandlers.js');
const apps = read('Apps.page');

function cut(source, name) {
	const start = source.indexOf(`function ${name}(`);
	assert.notEqual(start, -1, `${name} exists`);
	return source.slice(start, source.indexOf('\n}\n', start) + 3);
}
const failBlock = helpers.match(/\.fail\((function\(result\)\{\n\t\tif \( ! options\.noSpinner \)[\s\S]*?\n\t\})\);\n\}/);
const errorBlock = apps.match(/\$\(document\)\.ajaxError\((function[\s\S]*?\n\})\);/);
assert.ok(failBlock && errorBlock, 'both failure handlers exist');

function page() {
	const classes = { '#caViewportBlocker': new Set(['ca_hide']), '.ca_bottomBanner': new Set(['ca_hide']), body: new Set() };
	const handlers = {};
	const timers = [];
	const seen = { reloads: 0, closed: 0 };
	const $ = selector => {
		const set = classes[selector] ||= new Set();
		const self = {
			length: 1,
			addClass(name) { set.add(name); return self; },
			removeClass(name) { set.delete(name); return self; },
			find: $, text: () => self, html: () => '', empty: () => self, off: () => self,
			on(_event, handler) { handlers[selector] = handler; return self; },
		};
		return self;
	};
	const context = {
		$, data: {}, options: { action: 'get_content', noSpinner: true }, postCount: 0,
		execURL: '/exec.php', tr: text => text,
		window: { location: { reload() { seen.reloads++; } } },
		swal: { close() { seen.closed++; seen.bannerHiddenAtClose = classes['.ca_bottomBanner'].has('ca_hide'); } },
		myCloseSpinner() {}, caDownloadFatalLogs() {}, caAppendFatalActionDetail() {}, caAppendPhpLogTail() {},
		setInterval() {}, clearInterval() {}, clearTimeout() {},
		setTimeout(run, delay) { timers.push({ run, delay }); return timers.length; },
	};
	vm.createContext(context);
	for (const name of ['caShowFatalErrorBanner', 'caDismissFatalReloadBanner', 'caShowReloadNoticeBanner', 'caHandleMemoryRaised']) vm.runInContext(cut(helpers, name), context);
	vm.runInContext(cut(clicks, 'caShowTransientBanner'), context);
	return {
		context, timers, seen, handlers,
		has: (selector, name) => classes[selector].has(name),
		fail: vm.runInContext(`(${failBlock[1]})`, context),
		ajaxError: vm.runInContext(`(${errorBlock[1]})`, context),
	};
}
const raised = { status: 500, responseJSON: { memoryRaised: true } };

for (const start of [p => p.fail(raised), p => p.ajaxError({}, raised, { url: '/exec.php' })]) {
	const p = page();
	p.context.caShowFatalErrorBanner('earlier failure');
	start(p);
	p.fail({ status: 0 });
	p.fail(raised);
	assert.ok(!p.has('body', 'caFatalError'), 'the countdown replaces the error banner');
	assert.ok(p.has('body', 'caMemoryReload'), 'the reload countdown is shown');
	assert.deepEqual(p.timers.map(t => t.delay), [3000], 'one countdown of 3 seconds');
	assert.equal(p.seen.reloads, 0, 'the page does not reload before the countdown ends');
	p.timers[0].run();
	assert.equal(p.seen.reloads, 1, 'the page reloads after the countdown');
}

{
	const p = page();
	p.ajaxError({}, raised, { url: '/other.php' });
	assert.equal(p.timers.length, 0, 'other addresses are ignored');
	p.context.data.quittingUpdate = true;
	p.fail(raised);
	p.ajaxError({}, raised, { url: '/exec.php' });
	assert.equal(p.timers.length, 0, 'EXIT during a feed update is not replaced by a reload');
}

{
	const p = page();
	let done;
	p.context.caShowReloadNoticeBanner(reload => { done = reload; });
	p.fail(raised);
	assert.deepEqual(p.timers.map(t => t.delay), [10000], 'a countdown that is already running is kept');
	p.timers[0].run();
	assert.ok(done, 'its work before the reload still runs');
	p.fail(raised);
	assert.equal(p.timers[1].delay, 3000, 'if that work runs out of memory the page still reloads');
}

for (const result of [{ status: 500 }, { status: 0 }, { status: 500, responseJSON: {} }, { status: 500, responseJSON: { memoryRaised: 'no' } }]) {
	const p = page();
	p.fail(result);
	assert.equal(p.timers.length, 0, 'any other failure does not reload');
	assert.equal(p.seen.closed, 1, 'the open dialog is closed once');
	assert.equal(p.seen.bannerHiddenAtClose, true, 'an open dialog is closed before the banner shows');
	assert.ok(p.has('body', 'caFatalError'), 'CA is hidden while the error banner shows');
	assert.ok(p.has('#caViewportBlocker', 'ca_hide'), 'the rest of the page is not blocked');
	assert.ok(!p.has('.ca_bottomBanner', 'ca_hide'), 'the error banner is shown');
	p.handlers['.ca_fatalIgnoreBtn']();
	assert.ok(!p.has('body', 'caFatalError'), 'Ignore shows CA again');
	assert.ok(p.has('.ca_bottomBanner', 'ca_hide'), 'Ignore closes the banner');
}

{
	const p = page();
	p.context.caShowTransientBanner('short message');
	p.fail({ status: 500 });
	p.timers[0].run();
	assert.ok(!p.has('.ca_bottomBanner', 'ca_hide'), 'the end of a short message leaves the error banner up');
	p.context.caShowTransientBanner('another');
	assert.equal(p.timers.length, 1, 'a short message does not start over the error banner');
}

const css = read('skins/Narrow/styles/community.applications.css');
const rule = css.match(/\tbody\.caFatalError :is\([\s\S]*?\{\s*visibility: hidden !important;\s*\}/);
assert.ok(rule, 'the rule that hides CA exists');
for (const part of ['.mainArea', '.menuItems', '.searchAreaHolder', '.sidebar', '.ca_modal_overlay', '.sweet-overlay', '.sweet-alert', '.mfp-wrap', '#caDiffView']) {
	assert.ok(rule[0].includes(part), `${part} is hidden with the error banner`);
}

console.log('PASS: failed requests reload only after the memory limit was raised');
