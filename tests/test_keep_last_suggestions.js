// Runs the real library and the real patch from Apps.page against a tiny DOM stub.
const fs=require('node:fs'),vm=require('node:vm'),path=require('node:path'),{assert}=require('./chatty.cjs');
const root=path.join(__dirname,'../source/community.applications/usr/local/emhttp/plugins/community.applications');
const src=fs.readFileSync(root+'/Apps.page','utf8').replace(/\r/g,'');
const lib=fs.readFileSync(root+'/javascript/libraries.js','utf8').split('\n').find(l=>l.includes('r.prototype={set list'));
class El{constructor(t){this.nodeName=t;this.children=[];this.a={};this.l={};this.value='';this.style={}}
 setAttribute(k,v){this.a[k]=String(v)} getAttribute(k){return k in this.a?this.a[k]:null} hasAttribute(k){return k in this.a} removeAttribute(k){delete this.a[k]}
 appendChild(c){this.children.push(c);c.parentNode=this;return c} insertBefore(c){return this.appendChild(c)}
 addEventListener(e,f){(this.l[e]=this.l[e]||[]).push(f)} dispatchEvent(e){(this.l[e.type]||[]).forEach(f=>f.call(this,e));return true}
 set innerHTML(v){this.children=[]} get innerHTML(){return ''}}
const document={readyState:'loading',activeElement:null,addEventListener(){},createElement:t=>new El(t),querySelector:()=>null,querySelectorAll:()=>[],createEvent:()=>({initEvent(t){this.type=t}})};
/* Only the two search boxes and element lists matter here; every other call is a no-op chain. */
const boxes={};
function stub$(u){const el=typeof u==='string'?boxes[u]:u;const chain=new Proxy({},{get:(_,k)=>(...a)=>{
 if(k==='empty'&&el)el.children=[];
 if(k==='val'&&el&&a.length)el.value=a[0];
 return chain}});return chain}
stub$.trim=v=>String(v).trim();
const ctx={data:{},document,Document:El,Element:El,console,$:stub$};ctx.self=ctx;ctx.window=ctx;vm.createContext(ctx);
vm.runInContext(lib,ctx);
const f=Math.min(...['var caAwesompleteEvaluate','function caSuggestionItem('].map(s=>src.indexOf(s)).filter(n=>n>0)),g=src.indexOf('searchBoxInput = $("#searchBox")',f);
assert.ok(f>0&&g>f,'suggestion setup exists');
/* Runs the evaluate patch and the filter helpers together, up to the first instance. */
vm.runInContext(src.slice(f,g),ctx);
const parent=new El('div'),input=new El('input');parent.appendChild(input);ctx.input=input;
const A=vm.runInContext(`new Awesomplete(input,{minChars:2,sort:false,filter:caSuggestionFilter,item:(t)=>{var l=document.createElement('li');l.text=String(t);return l}})`,ctx);
A.list=['Plex','Plexamp','Jellyfin'];
const type=v=>{input.value=v;input.dispatchEvent({type:'input'})};const shown=()=>A.opened?A.ul.children.map(c=>c.text).join():'';
type('zz');assert.equal(shown(),'', 'a term that never matched shows no suggestions');
type('ple');assert.equal(shown(),'Plex,Plexamp', '"ple" shows Plex and Plexamp');
A.goto(1);type('plez');assert.equal(shown(),'Plex,Plexamp', 'the last suggestions stay when "plez" matches nothing');assert.equal(A.selected,false, 'no suggestion is highlighted after the text changed');
A.close();assert.equal(shown(),'', 'closing hides the suggestions');A.evaluate();assert.equal(shown(),'Plex,Plexamp', 'the last suggestions come back when the box is opened again');
type('jel');assert.equal(shown(),'Jellyfin', 'a new match replaces the old suggestions');
type('j');assert.equal(shown(),'', 'one letter is too short for suggestions');type('zzz');assert.equal(shown(),'', 'the old suggestions do not come back after the box was too short');

/* Nothing matched is announced, not the suggestion that was highlighted. */
type('ple');A.goto(1);type('plez');assert.equal(A.status.textContent,'No results found', 'screen readers are told that nothing was found');

/* The input stops pointing at the suggestion that was highlighted. */
type('ple');A.goto(1);assert.ok(input.hasAttribute('aria-activedescendant'), 'the box points at the highlighted suggestion');type('plez');assert.equal(input.hasAttribute('aria-activedescendant'),false, 'the box points at no suggestion after the text changed');

/* Spaces alone count as an empty box. */
type('ple');type('   ');assert.equal(shown(),'', 'a box with only spaces shows no suggestions');

/* A term put in the box by code does not inherit the previous suggestions. */
type('ple');A.close();input.value='zzz';A.evaluate();assert.equal(shown(),'', 'a term set while the list was closed shows no old suggestions');
type('ple');input.value='zzz';A.evaluate();assert.equal(shown(),'', 'a term set while the list was open shows no old suggestions');

/* A new suggestion list loaded while the box has focus does not keep chips from the old one. */
const populate=src.match(/^function populateAutoComplete\(after\) \{\n[\s\S]*?\n\}/m);assert.ok(populate,'populateAutoComplete exists');
for(const other of ['inlineSearchAwesomplete','searchBoxAwesomplete']){
 const idle={close(){}};
 Object.assign(ctx,{searchBoxAwesomplete:idle,inlineSearchAwesomplete:idle,awesompleteSearch(){},postNoSpin:(d,cb)=>cb({autocomplete:['Plex','Plexamp','Jellyfin']})});
 ctx[other]=A;vm.runInContext(populate[0],ctx);ctx.populateAutoComplete();
 type('plex');type('plexz');assert.equal(shown(),'Plex,Plexamp', `${other}: the last suggestions stay before the list is replaced`);
 let closedByList=null;const list=Object.getOwnPropertyDescriptor(Object.getPrototypeOf(A),'list').set;
 Object.defineProperty(A,'list',{configurable:true,set(v){list.call(A,v);closedByList=!A.opened}});
 document.activeElement=input;ctx.postNoSpin=(d,cb)=>cb({autocomplete:['Sonarr']});ctx.populateAutoComplete();
 document.activeElement=null;delete A.list;assert.equal(closedByList,true,`${other}: a new list closes the old suggestions`);
 A.list=['Plex','Plexamp','Jellyfin'];A.minChars=2;
}

/* Clearing the search forgets the suggestions, even when the next term is pasted whole. */
const fn=name=>{const m=src.match(new RegExp('^function '+name+'\\(\\) \\{\\n[\\s\\S]*?\\n\\}','m'));assert.ok(m,name+' exists');return m[0]};
boxes['#caInlineSearchBox']=input;
Object.assign(ctx,{data:{},inlineSearchAwesomplete:A,searchBoxAwesomplete:null});
for(const name of ['hideSortIcons','caLeaveDockerMode','caSyncSearchFilterCollapsed','caSyncHomeSearchSubtitle'])ctx[name]=()=>{};
vm.runInContext(fn('caForgetSuggestions')+'\n'+fn('clearSearchBox'),ctx);
type('ple');ctx.clearSearchBox();assert.equal(input.value,'', 'clearing the search empties the box');type('qqqq');assert.equal(shown(),'', 'a pasted term after clearing shows no old suggestions');

/* A menu click during a search closes the strip with a blank box, so nothing reopens it. */
type('ple');let atClose=null;input.addEventListener('awesomplete-close',()=>{atClose=input.value});
ctx.caForgetSuggestions();assert.equal(A.opened,false, 'forgetting the suggestions closes the list');assert.equal(A.ul.children.length,0, 'forgetting the suggestions empties the list');assert.equal(atClose,'', 'the box was already blank when the list closed');

/* Docker Hub searches show no suggestions, and starting one keeps the typed term. */
for(const name of ['scrollToTop','hideMultiInstall'])ctx[name]=()=>{};
boxes['#searchBox']=new El('input');ctx.post=()=>({fail(){}});
vm.runInContext(fn('dockerSearch'),ctx);
for(const other of ['inlineSearchAwesomplete','searchBoxAwesomplete']){
 Object.assign(ctx,{data:{searchActive:true},inlineSearchAwesomplete:null,searchBoxAwesomplete:null});ctx[other]=A;
 type('ple');assert.equal(shown(),'Plex,Plexamp',`${other}: an app search shows suggestions`);
 let dockerAtClose=null;input.addEventListener('awesomplete-close',()=>{if(dockerAtClose===null)dockerAtClose=!!ctx.data.docker});
 ctx.dockerSearch();assert.equal(shown(),'',`${other}: starting a Docker Hub search closes the suggestions`);
 assert.equal(dockerAtClose,true,`${other}: Docker Hub mode is on before the list closes, so the strip does not reopen`);
 assert.equal(input.value,'ple',`${other}: starting a Docker Hub search keeps the typed term`);
 type('plex');assert.equal(shown(),'',`${other}: typing during a Docker Hub search shows no suggestions`);
 A.evaluate();assert.equal(shown(),'',`${other}: checking the term again during a Docker Hub search shows no suggestions`);
 ctx.data.docker='';A.evaluate();assert.equal(shown(),'Plex,Plexamp',`${other}: the suggestions return once Docker Hub mode is off`);
}

/* Both ways back to an app search with the term kept, the Apps button and a category, refill the strip. */
const clickSrc=fs.readFileSync(root+'/javascript/clickHandlers.js','utf8').replace(/\r/g,'');
const appsClick=clickSrc.match(/\$\("body"\)\.on\("click", "\.templateSearch", (function\(\) \{\n[\s\S]*?\n\t\})\);/);assert.ok(appsClick,'the Apps button handler exists');
const getContent=src.match(/^function getContent\([^)]*\) \{\n[\s\S]*?\n\}/m);assert.ok(getContent,'getContent exists');
for(const name of ['getMaxPerPage','enableSearch','caRefreshSortMenu','doSearch'])ctx[name]=()=>{};
stub$.find=()=>null;ctx.cssVar=()=>'';
vm.runInContext(fn('caLeaveDockerMode')+'\n'+getContent[0].replace(/<\?=.*?\?>/g,'')+'\nvar appsClick='+appsClick[1],ctx);
for(const [name,leave] of [['the Apps button',()=>ctx.appsClick()],['a category',()=>ctx.getContent(false,'Media','Media',false)]]){
 Object.assign(ctx,{data:{searchActive:true,searchFlag:true},inlineSearchAwesomplete:A,searchBoxAwesomplete:null});
 type('ple');ctx.dockerSearch();type('plex');assert.equal(shown(),'',`${name}: no suggestions before leaving Docker Hub`);
 leave();assert.ok(!ctx.data.docker,`${name} leaves Docker Hub`);assert.equal(shown(),'Plex,Plexamp',`${name} brings the suggestions back`);
}

/* Opening the narrow screen search during a Docker Hub search does not open an empty list. */
const helpers=fs.readFileSync(root+'/javascript/helpers.js','utf8').replace(/\r/g,'');
const openModal=helpers.match(/^function caOpenSearchModal\(options\) \{\n[\s\S]*?\n\}/m);assert.ok(openModal,'caOpenSearchModal exists');
for(const name of ['caRestoreCommittedSearchTermIntoBoxIfEmpty','caInitSearchModalSuggestionInputMode','caKickSearchModalAwesomplete','caSyncSearchModalClearButton'])ctx[name]=()=>{};
ctx.requestAnimationFrame=ctx.setTimeout=cb=>cb();
const plain$=ctx.$;ctx.$=Object.assign(s=>s==='#searchBox'?{val:()=>'plex',trigger(){}}:plain$(s),{trim:plain$.trim});
vm.runInContext(openModal[0],ctx);
Object.assign(ctx,{data:{docker:'searching docker'},inlineSearchAwesomplete:null,searchBoxAwesomplete:A});A.evaluate();
ctx.caOpenSearchModal();assert.equal(A.opened,false,'the narrow screen list stays closed during a Docker Hub search');
ctx.data={};ctx.caOpenSearchModal();assert.equal(A.opened,true,'the narrow screen list opens for an app search');
ctx.$=plain$;

/* The menu paths that blank the box without clearSearchBox forget them too. */
const clicks=fs.readFileSync(root+'/javascript/clickHandlers.js','utf8');
assert.equal((clicks.match(/\$\("#searchBox"\)\.val\(""\);\s+data\.committedSearchFilter = "";\s+caForgetSuggestions\(\);/g)||[]).length,2, 'both menu paths that blank the box forget the suggestions');
console.log('PASS: suggestions stay when nothing matches and reset below the minimum length');
