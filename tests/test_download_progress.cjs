// Run with: node tests/test_download_progress.cjs
// Download progress: the bar in the footer of every page, and the copies in CA's dialog and sidebar.
const { assert } = require('./chatty.cjs');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const plugin = path.join(__dirname, '../source/community.applications/usr/local/emhttp/plugins/community.applications');
const read = file => fs.readFileSync(path.join(plugin, file), 'utf8');

// A clock that only moves when the test says so.
function fakeClock() {
	let now = 1000000, next = 1;
	const timers = new Map();
	return {
		Date: {now: () => now},
		setTimeout: (callback, delay) => { timers.set(next, {callback, at: now + delay}); return next++; },
		clearTimeout: id => timers.delete(id),
		tick(ms) {
			const end = now + ms;
			for (;;) {
				const due = [...timers].filter(([, timer]) => timer.at <= end).sort((a, b) => a[1].at - b[1].at)[0];
				if (!due) break;
				timers.delete(due[0]);
				now = due[1].at;
				due[1].callback();
			}
			now = end;
		},
	};
}

function subscriber(context) {
	const sub = {started: 0};
	context.NchanSubscriber = function(channel) {
		sub.channel = channel;
		this.on = (event, callback) => { sub.send = callback; };
		this.start = () => { sub.started++; };
	};
	return sub;
}

// Send one message a second, the way curl reports progress.
function download(page, seconds, text = 'feed') {
	for (let i = 0; i < seconds; i++) {
		page.sub.send(`${text} ${i}`);
		page.clock.tick(1000);
	}
}

function footerPage(footer = {}) {
	const css = {'background-color': 'rgb(1, 1, 1)', color: 'rgb(2, 2, 2)', position: 'fixed', ...footer};
	const clock = fakeClock();
	const page = {clock, bar: null};
	const $ = arg => {
		if (typeof arg === 'function') {
			page.madeBeforeReady = page.sub.channel !== undefined;
			return arg();
		}
		if (arg === '#footer') return {css: name => css[name], outerHeight: () => 28};
		if (arg === 'body') return {css: () => 'rgb(9, 9, 9)'};
		const bar = {
			styles: {},
			css(name, value) { typeof name === 'object' ? Object.assign(bar.styles, name) : bar.styles[name] = value; return bar; },
			appendTo() { page.bar = bar; return bar; },
			text(value) { bar.content = value; return bar; },
			remove() { page.bar = null; },
		};
		return bar;
	};
	const context = {$, ...clock};
	page.sub = subscriber(context);
	const script = [...read('ca_browser_back_helper.page').matchAll(/<script>([^]*?)<\/script>/g)]
		.map(match => match[1]).find(text => text.includes('ca_downloadProgress'));
	vm.runInNewContext(script, context);
	return page;
}

let page = footerPage();
assert.equal(page.sub.channel, '/sub/ca_downloadProgress', 'the footer listens to the channel CA publishes to');
assert.equal(page.madeBeforeReady, true, 'the subscriber is made before the page is ready, so that downloading a file does not stop it');
assert.equal(page.sub.started, 1, 'the footer starts listening once');
download(page, 5);
assert.equal(page.bar, null, 'a download shorter than 5 seconds shows nothing in the footer');
download(page, 1);
assert.equal(page.bar.content, 'feed 0', 'after 5 seconds the footer shows the progress');
assert.equal(page.bar.styles['min-height'], 28, 'the bar is as high as the footer');
assert.equal(page.bar.styles.backgroundColor, 'rgb(1, 1, 1)', 'the bar has the background of the footer');

page.sub.send('');
page.clock.tick(1000);
download(page, 3, 'more');
assert.equal(page.bar.content, 'more 2', 'another download finishing does not hide the bar while one is still going');
page.sub.send('');
page.clock.tick(2000);
assert.equal(page.bar, null, 'the bar goes away 2 seconds after the last download finishes');

download(page, 7);
page.clock.tick(30000);
assert.ok(page.bar, 'the bar stays while a very slow download sends nothing new for 30 seconds');
page.clock.tick(30000);
assert.equal(page.bar, null, 'the bar goes away by itself when a download dies without finishing');

page = footerPage();
page.sub.send('left over');
page.clock.tick(120000);
assert.equal(page.bar, null, 'a message left over from a killed download never shows the bar');
page.sub.send('feed');
assert.equal(page.bar, null, 'a download long after a left over message still waits its own 5 seconds');

page = footerPage();
for (let i = 0; i < 3; i++) {
	download(page, 3);
	page.sub.send('');
}
assert.ok(page.bar, 'short downloads that finish in between do not keep the bar from showing');

page = footerPage({'background-color': 'rgba(0, 0, 0, 0)', position: 'static'});
download(page, 6);
assert.equal(page.bar.styles.backgroundColor, 'rgb(9, 9, 9)', 'a footer without a background uses the background of the page');
assert.equal(page.bar.styles['min-height'], undefined, 'a footer that is not fixed does not set the height of the bar');

// CA's own copies.
function appsPage() {
	const clock = fakeClock();
	const page = {clock, copies: [{hidden: true, text: ''}]};
	const $ = selector => ({
		get length() { return page.copies.filter(copy => copy.hidden).length; },
		addClass() { page.copies.forEach(copy => { copy.hidden = true; }); },
		removeClass() { page.copies.forEach(copy => { copy.hidden = false; }); },
		text(value) { page.copies.forEach(copy => { copy.text = value; }); },
	});
	const context = {$, ...clock, caSyncSidenavBottomPadding() {}};
	page.sub = subscriber(context);
	const source = read('Apps.page');
	const made = source.match(/^var downloadProgress = new NchanSubscriber.*$/m);
	assert.ok(made && made.index < source.search(/^\$\(function\(\)\{/m), 'Apps.page makes its subscriber before the page is ready');
	const start = source.indexOf('var downloadProgressStarted');
	const last = 'downloadProgress.start();';
	const end = source.indexOf(last, start);
	assert.ok(start > 0 && end > start, 'Apps.page still has the code this test runs');
	vm.runInNewContext(made[0] + source.slice(start, end + last.length), context);
	assert.equal(page.sub.channel, '/sub/ca_downloadProgress', 'Apps.page listens to the channel CA publishes to');
	return page;
}

page = appsPage();
download(page, 4);
assert.equal(page.copies[0].hidden, true, 'CA shows nothing in the first 5 seconds');
download(page, 2);
assert.equal(page.copies[0].hidden, false, 'CA shows the progress after 5 seconds');
page.copies.push({hidden: true, text: ''});
download(page, 1, 'side');
assert.deepEqual(page.copies[1], {hidden: false, text: 'side 0'}, 'a sidebar opened during the download shows the progress with the next message');
page.sub.send('');
page.clock.tick(1000);
download(page, 3);
assert.equal(page.copies[1].hidden, false, 'another download finishing does not hide it while one is still going');
page.sub.send('');
page.clock.tick(2000);
assert.ok(page.copies.every(copy => copy.hidden), 'CA hides the progress 2 seconds after the last download finishes');

page = appsPage();
download(page, 7);
page.clock.tick(60000);
assert.ok(page.copies.every(copy => copy.hidden), 'CA hides the progress of a download that died without finishing');
page = appsPage();
page.sub.send('left over');
page.clock.tick(30000);
assert.equal(page.copies[0].hidden, true, 'CA does not show a message left over from a killed download');
page = appsPage();
for (let i = 0; i < 3; i++) {
	download(page, 3);
	page.sub.send('');
}
assert.equal(page.copies[0].hidden, false, 'short downloads that finish in between do not keep CA from showing the progress');

const hides = read('skins/Narrow/styles/community.applications.css').match(/^.*\.caDownloadProgress.* \.caFooterProgress \{$/gm) || [];
assert.equal(hides.length, 2, 'the dialog and the sidebar each have a rule that hides the footer copy');
assert.ok(hides.every(rule => rule.includes('.caDownloadProgress:not(.ca_hide)')), 'the footer copy only hides while the other copy is visible');
