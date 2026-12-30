/* Making a repository the favourite shows a heart on its cards at once. Most repository names
   have an apostrophe, as in "binhex's Repository". */
const { assert, test } = require('./chatty.cjs');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const page = fs.readFileSync(path.join(__dirname, '../source/community.applications/usr/local/emhttp/plugins/community.applications/Apps.page'), 'utf8');
const setFavourite = page.match(/^function setFavourite\([^]*?^}/m)[0];

/* Click Favourite for a repository. Returns the repositories of the cards that show the heart afterwards. */
function hearts(repositories, clicked, before = '') {
	const cards = repositories.map(name => ({ name, classes: new Set([name === before ? 'favCardBackgroundShow' : 'favCardBackgroundHide']) }));
	const wrap = card => ({
		data: () => card.name,
		addClass(name) { card.classes.add(name); return this; },
		removeClass(name) { card.classes.delete(name); return this; },
	});
	const button = { toggleClass() {}, data: () => clicked };
	const context = vm.createContext({
		$: what => what === '.favCardBackground' ? { each(callback) { cards.forEach(card => callback.call(card)); } } : what === button ? button : wrap(what),
		/* The server answers with the new favourite, or with nothing when it was the favourite already. */
		post(request, done) { done({ status: 'ok', fav: request.repository === before ? '' : request.repository }); },
		setFavRepoSearch() {},
		button,
	});
	vm.runInContext(setFavourite + '\nsetFavourite(button);', context);
	return cards.filter(card => card.classes.has('favCardBackgroundShow') && !card.classes.has('favCardBackgroundHide')).map(card => card.name);
}

/* An installed app that is not in the feed has no repository name. */
const names = ["binhex's Repository", 'linuxserver.io', "Bob's and Al's Repository", ''];
test('the cards of the new favourite show the heart', () => {
	for (const name of names.filter(Boolean)) assert.deepEqual(hearts(names, name), [name], name);
});
test('the heart moves from the old favourite to the new one', () => {
	assert.deepEqual(hearts(names, names[0], names[1]), [names[0]]);
});
test('no card shows the heart after the favourite is cleared', () => {
	assert.deepEqual(hearts(names, names[0], names[0]), []);
});
