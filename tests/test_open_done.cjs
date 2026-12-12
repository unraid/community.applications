// Run with: node tests/test_open_done.cjs
const fs=require('node:fs'),vm=require('node:vm'),assert=require('node:assert/strict'),path=require('node:path');
const page=fs.readFileSync(path.join(__dirname, '../source/community.applications/usr/local/emhttp/plugins/community.applications/Apps.page'),'utf8'),start=page.indexOf('const originalOpenDone = openDone;');
const code=page.slice(start,page.indexOf('\n/**',start));
for(const auto of [true,false]) for(const outcome of ['same','replacement']) {
 let dialog={innerHTML:'<b>output</b>',innerText:'output'},timer,posts=0,clicks=0,hides=0,original=0,flagReads=0;
 const $=()=>({hide(){hides++},is(){return true},trigger(){clicks++}});
 const postNoSpin=(opts,callback)=>{posts++;assert.equal(opts.action,'saveInstallLog');assert.equal(opts.contents,'<b>output</b>');assert.equal(callback,undefined);assert.equal(flagReads,0);return {}; };
 const ctx={$,postNoSpin,swal:{confirm(){clicks++}},document:{getElementById:()=>dialog},execURL:'/exec',openDone(){original++;return true},setTimeout(fn,ms){assert.equal(ms,3000);timer=fn},console:{error(){}}};
 Object.defineProperty(ctx,'ca_done_override',{get(){flagReads++;return auto},set(){}});
 vm.createContext(ctx);vm.runInContext(code,ctx);
 ctx.openDone('progress');assert.equal(posts,0);assert.equal(original,1);
 ctx.openDone('_DONE_');assert.equal(posts,1);assert.equal(original,2);assert.equal(flagReads,1);assert.equal(Boolean(timer),auto);
 ctx.openDone('_DONE_');assert.equal(posts,1);assert.equal(original,3);
 const completed=dialog;if(outcome==='replacement')dialog={};
 assert.equal(Boolean(timer),auto);assert.equal(clicks,0);
 if(timer)timer();assert.equal(clicks,auto&&outcome==='same'?1:0);
 assert.equal(hides,auto?1:0);
 dialog=completed;ctx.openDone('_DONE_');assert.equal(posts,1);assert.equal(original,4);
 dialog={innerHTML:'<b>output</b>',innerText:'output'};flagReads=0;ctx.openDone('_DONE_');assert.equal(posts,2);assert.equal(original,5);assert.equal(flagReads,1);
 ctx.openDone('_DONE_');assert.equal(posts,2);assert.equal(original,6);
}
{
 let dialog={innerHTML:'Docker done'}, auto=true, posts=[], timers=[], confirms=0;
 const $=()=>({hide(){},is(){return true}});
 const ctx={$,swal:{confirm(){confirms++}},postNoSpin(options){posts.push(options.contents);},
  document:{getElementById(){return dialog;}},openDone(){return true;},
  setTimeout(fn,ms){assert.equal(ms,3000);timers.push(fn);}};
 Object.defineProperty(ctx,'ca_done_override',{get(){return auto;},set(value){auto=value;}});
 vm.createContext(ctx);vm.runInContext(code,ctx);
 ctx.openDone('_DONE_');ctx.openDone('_DONE_');
 assert.deepEqual(posts,['Docker done']);assert.equal(timers.length,1);
 timers.shift()();assert.equal(confirms,1);
 dialog={innerHTML:'Plugin done'};auto=true;
 ctx.openDone('_DONE_');ctx.openDone('_DONE_');
 assert.deepEqual(posts,['Docker done','Plugin done']);assert.equal(timers.length,1);
 timers.shift()();assert.equal(confirms,2);
}
console.log('PASS: each Done dialog saves once and auto-confirms its own dialog');
