/* The Pin button shows or hides the Pinned badge on every card of the same app, also when the cards have another form of its image name. */
const { assert } = require('./chatty.cjs');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const page = fs.readFileSync(path.join(__dirname, '../source/community.applications/usr/local/emhttp/plugins/community.applications/Apps.page'), 'utf8');
const source = page.match(/^function pinApp\([\s\S]*?^\}/m);
assert.ok(source, 'pinApp exists');

/* The server gives every form of one image the same data-pindata. */
const cards = ["me/app&O'App", "me/app&O'App", 'me/other&App'].map((pin) => ({ pin, shown: false }));
const button = { pin: "me/app&O'App", pinned: false };
const posts = [];
const $ = (target) => {
	if (target === '.pinnedCardBackground') return {
		filter(check) { const found = cards.filter((card) => check.call(card)); return { toggle(show) { found.forEach((card) => { card.shown = show; }); } }; },
	};
	return { attr: () => target.pin, toggleClass() { target.pinned = !target.pinned; return this; }, hasClass: () => target.pinned, addClass() { return this; }, removeClass() { return this; } };
};
const context = { $, post(options) { posts.push(options); } };
vm.runInNewContext(source[0], context);

cards[1].shown = true; // A badge that is shown already stays shown.
context.pinApp(button, 'me/app:latest', "O'App");
assert.equal(cards.map((card) => card.shown).join(), 'true,true,false', 'pinning marks each card of the app and no other');
assert.equal(posts[0].repository, 'me/app:latest', 'the server gets the image name as the app has it');
context.pinApp(button, 'me/app:latest', "O'App");
assert.equal(cards.map((card) => card.shown).join(), 'false,false,false', 'unpinning clears them again');
