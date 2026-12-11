// Run with: node tests/test_open_done.cjs
const fs=require('node:fs'),vm=require('node:vm'),assert=require('node:assert/strict'),path=require('node:path');
const page=fs.readFileSync(path.join(__dirname, '../source/community.applications/usr/local/emhttp/plugins/community.applications/Apps.page'),'utf8'),start=page.indexOf('const originalOpenDone = openDone;');
const code=page.slice(start,page.indexOf('\n/**',start));
for(const auto of [true,false]) for(const outcome of ['success','failure','network','replacement']) {
 let dialog={innerText:'output'},timer,posts=0,clicks=0,hides=0,original=0,done,fail,flagReads=0;
 const $=()=>({hide(){hides++},is(){return true},trigger(){clicks++}});
 const postNoSpin=(opts,callback)=>{posts++;assert.equal(opts.action,'saveInstallLog');assert.equal(opts.contents,'output');done=callback;return {fail(fn){fail=fn;return this}};};
 const ctx={$,postNoSpin,document:{getElementById:()=>dialog},execURL:'/exec',openDone(){original++;return true},setTimeout(fn,ms){assert.equal(ms,3000);timer=fn},console:{error(){}}};
 Object.defineProperty(ctx,'ca_done_override',{get(){flagReads++;return auto},set(){}});
 vm.createContext(ctx);vm.runInContext(code,ctx);
 ctx.openDone('progress');assert.equal(posts,0);assert.equal(original,1);
 ctx.openDone('_DONE_');assert.equal(posts,1);assert.equal(original,1);assert.equal(flagReads,0);assert(!timer);
 ctx.openDone('_DONE_');assert.equal(posts,1);
 const completed=dialog;if(outcome==='replacement')dialog={};
 if(outcome==='network')fail();else done({saved:outcome!=='failure'});
 assert.equal(Boolean(timer),auto&&outcome==='success');assert.equal(clicks,0);
 if(timer)timer();assert.equal(clicks,auto&&outcome==='success'?1:0);
 assert.equal(hides,auto&&outcome==='success'?1:0);
 dialog=completed;ctx.openDone('_DONE_');assert.equal(posts,1);
}
console.log('Passed: save precedes autoclick check and original handler; only DONE saves; repeats ignored; successful autoclick waits 3s; manual and failure paths do not click.');
