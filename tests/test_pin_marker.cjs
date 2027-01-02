/* The Pin button changes the marker of every card of the same app, also when the cards have another form of its image name. */
const { assert } = require('./chatty.cjs');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const page = fs.readFileSync(path.join(__dirname, '../source/community.applications/usr/local/emhttp/plugins/community.applications/Apps.page'), 'utf8');
const source = page.match(/^function pinApp\([\s\S]*?^\}/m);
assert.ok(source, 'pinApp exists');

/* The server gives every form of one image the same data-pindata. */
const cards = ["me/app&O'App", "me/app&O'App", 'me/other&App'].map((pin) => ({ pin, shown: false }));
const button = { pin: "me/app&O'App" };
const posts = [];
const $ = (target) => {
	if (target === '.pinnedCard') return {
		filter(check) { const found = cards.filter((card) => check.call(card)); return { toggle() { found.forEach((card) => { card.shown = !card.shown; }); } }; },
	};
	return { attr: () => target.pin, toggleClass() { return this; }, addClass() { return this; }, removeClass() { return this; } };
};
const context = { $, post(options) { posts.push(options); } };
vm.runInNewContext(source[0], context);

context.pinApp(button, 'me/app:latest', "O'App");
assert.equal(cards.map((card) => card.shown).join(), 'true,true,false', 'pinning marks each card of the app and no other');
assert.equal(posts[0].repository, 'me/app:latest', 'the server gets the image name as the app has it');
context.pinApp(button, 'me/app:latest', "O'App");
assert.equal(cards.map((card) => card.shown).join(), 'false,false,false', 'unpinning clears them again');
