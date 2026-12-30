const fs = require('node:fs');
const vm = require('node:vm');
const { assert } = require('./chatty.cjs');
const source = fs.readFileSync('source/community.applications/usr/local/emhttp/plugins/community.applications/Apps.page','utf8') + '\n' + fs.readFileSync('source/community.applications/usr/local/emhttp/plugins/community.applications/javascript/statistics.js','utf8');
const extract = name => source.match(new RegExp('^function '+name+'\\(.*?^}', 'ms'))[0];
const pending = []; let rendered = [];
const chain = new Proxy({}, {get: (_, name) => (...args) => {
  if (name === 'html' && args.length) rendered.push(args[0]);
  if (name === 'html' && !args.length) return 'loading';
  return chain;
}});
const env = {window:{}, data:{}, $:()=>chain, mySpinner(){},disableSearch(){},caSessSet(){},saveState(){},
 post:(_,done)=>pending.push(done),myCloseSpinner(){}, caRelocatePopupActions(){throw new Error('rendered');}};
vm.createContext(env); vm.runInContext(extract('showSidebarApp'),env);
env.showSidebarApp('first','First'); env.showSidebarApp('second','Second');
assert.equal(env.caSidebarIsApp ?? env.window.caSidebarIsApp, true, 'the sidebar of an app is known as one');
rendered=[];
pending[0]({description:'old'});
assert.deepEqual(rendered,[], 'older response must not render');
assert.throws(()=>pending[1]({description:'current'}), /rendered/, 'the answer to the newest request gets as far as rendering');
assert.deepEqual(rendered,['current'], 'only the newest app is drawn in the sidebar');
for (const fn of ['closeSidebar','showAlternateView']) {
 const firstStatement = extract(fn).split('\n')[1];
 vm.runInContext(firstStatement,env);
 rendered=[];
 pending[1]({description:'closed'});
 assert.deepEqual(rendered,[],fn+' invalidates pending responses');
}
console.log('PASS: only the current sidebar request can render');

Object.assign(env, {context:{destroy(){}},caSessRemove(){},caSessGet(){return 'example';},tr:s=>s});
env.caRestartIfRepoIgnoreDirty = () => {};
vm.runInContext(['showRepoPopup','showModeration','caChangeLog','showStatistics'].map(extract).join('\n'),env);
const open = {
 changelog: () => env.caChangeLog(),
 statistics: () => env.showStatistics(),
 app: () => env.showSidebarApp('app','App'),
 repo: () => env.showRepoPopup('Repository'),
 moderation: () => env.showModeration('Repository','Repository')
};
for (const first of Object.keys(open)) for (const second of Object.keys(open)) {
 pending.length=0; open[first](); open[second](); rendered=[];
 assert.doesNotThrow(()=>pending[0]({description:'obsolete'}), 'superseded response must stop before rendering');
 assert.deepEqual(rendered,[], first+' response cannot replace '+second);
}
for (const first of Object.keys(open)) for (const close of ['closeSidebar','showAlternateView']) {
 pending.length=0;open[first]();
 vm.runInContext(extract(close).split('\n')[1],env);
 rendered=[];assert.doesNotThrow(()=>pending[0]({description:'obsolete'}), 'superseded response must stop before rendering');
 assert.deepEqual(rendered,[],first+' response invalidated by '+close);
}
console.log('PASS: app, repository and moderation responses share one generation');

console.log('PASS: delayed changelog and statistics cannot invalidate newer sidebar requests');
for (const name of ['showAlternateView', 'showRepoPopup'])
	assert.match(extract(name), /window\.caSidebarIsApp = false;/, `${name}: this sidebar is not about an app, so a finished task leaves it alone`);
