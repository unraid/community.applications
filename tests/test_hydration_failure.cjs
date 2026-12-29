const fs=require('node:fs'),vm=require('node:vm'),{assert}=require('./chatty.cjs');
const helpers=fs.readFileSync('source/community.applications/usr/local/emhttp/plugins/community.applications/javascript/helpers.js','utf8');
const page=fs.readFileSync('source/community.applications/usr/local/emhttp/plugins/community.applications/Apps.page','utf8');
const block=helpers.match(/\t\tif \(result && \(result.feedUpdated \|\| result.feedMismatch\)\) \{[\s\S]*?\n\t\t\}/)[0];
let message,flag,closed=0;
const env={result:{feedMismatch:true},options:{noSpinner:false},postCount:1,tr:s=>s,
 caSessSet:(key,value)=>flag=[key,value],caHandleForeignFeedUpdate:s=>message=s,myCloseSpinner:()=>closed++};
vm.createContext(env);vm.runInContext('(function(){'+block+'throw new Error("caller must not run");})()',env);
assert.match(message,/must reload.*Click anywhere/, 'the notice asks the user to click to reload');assert.deepEqual(flag,['ca_forceFeedReload','true'], 'the next page load is told to download the feed again');assert.equal(closed,1, 'the spinner is closed');
assert.match(page,/!caForceFeedReload &&/, 'the saved page is not restored when the feed is reloaded');assert.match(page,/caSessRemove\("ca_forceFeedReload"\)/, 'the reload request is cleared once it has been used');
message='unset';env.result={feedUpdated:true};env.postCount=1;
vm.runInContext('(function(){'+block+'})()',env);assert.equal(message,undefined, 'a feed updated in another tab uses the default notice');
assert.ok(!page.includes('caHandleHydrationFailure'), 'the old failure handler is gone');
console.log('PASS: mismatch uses existing reload notice, stops stale callbacks, and bypasses saved-state restore');

const update=page.match(/^function updateContent\(.*?^}/ms)[0];
let request;
const chain=new Proxy({}, {get:()=>()=>chain});
const boot={data:{},window:{caForceFeedReload:true},$:()=>chain,clearSearchBox(){},clearCategory(){},caLocalGet(){return '';},caLocalSet(){},disableSearch(){},post:o=>request=o};
vm.createContext(boot);vm.runInContext(update,boot);boot.updateContent(false,true);
assert.equal(request.action,'force_update', 'the reloaded page starts with a feed update');assert.equal(request.forceFeedRefresh,true, 'the feed update is forced');
console.log('PASS: mismatch recovery sends an explicit forced-feed refresh through normal bootstrap');
