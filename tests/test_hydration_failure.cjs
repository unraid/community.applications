const fs=require('node:fs'),vm=require('node:vm'),assert=require('node:assert/strict');
const helpers=fs.readFileSync('source/community.applications/usr/local/emhttp/plugins/community.applications/javascript/helpers.js','utf8');
const page=fs.readFileSync('source/community.applications/usr/local/emhttp/plugins/community.applications/Apps.page','utf8');
const block=helpers.match(/\t\tif \(result && \(result.feedUpdated \|\| result.feedMismatch\)\) \{[\s\S]*?\n\t\t\}/)[0];
let message,flag,closed=0;
const env={result:{feedMismatch:true},options:{noSpinner:false},postCount:1,tr:s=>s,
 caSessSet:(key,value)=>flag=[key,value],caHandleForeignFeedUpdate:s=>message=s,myCloseSpinner:()=>closed++};
vm.createContext(env);vm.runInContext('(function(){'+block+'throw new Error("caller must not run");})()',env);
assert.match(message,/must reload.*Click anywhere/);assert.deepEqual(flag,['ca_forceFeedReload','true']);assert.equal(closed,1);
assert.match(page,/!caForceFeedReload &&/);assert.match(page,/caSessRemove\("ca_forceFeedReload"\)/);
message='unset';env.result={feedUpdated:true};env.postCount=1;
vm.runInContext('(function(){'+block+'})()',env);assert.equal(message,undefined);
assert.ok(!page.includes('caHandleHydrationFailure'));
console.log('PASS: mismatch uses existing reload notice, stops stale callbacks, and bypasses saved-state restore');

const update=page.match(/^function updateContent\(.*?^}/ms)[0];
let request;
const chain=new Proxy({}, {get:()=>()=>chain});
const boot={window:{caForceFeedReload:true},$:()=>chain,clearSearchBox(){},clearCategory(){},caLocalGet(){return '';},caLocalSet(){},disableSearch(){},post:o=>request=o};
vm.createContext(boot);vm.runInContext(update,boot);boot.updateContent(false,true);
assert.equal(request.action,'force_update');assert.equal(request.forceFeedRefresh,true);
console.log('PASS: mismatch recovery sends an explicit forced-feed refresh through normal bootstrap');
