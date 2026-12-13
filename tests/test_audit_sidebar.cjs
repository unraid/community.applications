const fs = require('node:fs');
const vm = require('node:vm');
const assert = require('node:assert/strict');
const source = fs.readFileSync('source/community.applications/usr/local/emhttp/plugins/community.applications/Apps.page','utf8');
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
rendered=[];
pending[0]({description:'old'});
assert.deepEqual(rendered,[], 'older response must not render');
assert.throws(()=>pending[1]({description:'current'}), /rendered/);
assert.deepEqual(rendered,['current']);
for (const fn of ['closeSidebar','showAlternateView']) {
 const firstStatement = extract(fn).split('\n')[1];
 vm.runInContext(firstStatement,env);
 rendered=[];
 pending[1]({description:'closed'});
 assert.deepEqual(rendered,[],fn+' invalidates pending responses');
}
console.log('PASS: only the current sidebar request can render');
