// Runs the real library and the real patch from Apps.page against a tiny DOM stub.
const fs=require('node:fs'),vm=require('node:vm'),path=require('node:path'),assert=require('node:assert/strict');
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
const ctx={document,Document:El,Element:El,console,$:stub$};ctx.self=ctx;ctx.window=ctx;vm.createContext(ctx);
vm.runInContext(lib,ctx);
const f=Math.min(...['var caAwesompleteEvaluate','function caSuggestionItem('].map(s=>src.indexOf(s)).filter(n=>n>0)),g=src.indexOf('searchBoxInput = $("#searchBox")',f);
assert.ok(f>0&&g>f,'suggestion setup exists');
/* Runs the evaluate patch and the filter helpers together, up to the first instance. */
vm.runInContext(src.slice(f,g),ctx);
const parent=new El('div'),input=new El('input');parent.appendChild(input);ctx.input=input;
const A=vm.runInContext(`new Awesomplete(input,{minChars:2,sort:false,filter:caSuggestionFilter,item:(t)=>{var l=document.createElement('li');l.text=String(t);return l}})`,ctx);
A.list=['Plex','Plexamp','Jellyfin'];
const type=v=>{input.value=v;input.dispatchEvent({type:'input'})};const shown=()=>A.opened?A.ul.children.map(c=>c.text).join():'';
type('zz');assert.equal(shown(),'');
type('ple');assert.equal(shown(),'Plex,Plexamp');
A.goto(1);type('plez');assert.equal(shown(),'Plex,Plexamp');assert.equal(A.selected,false);
A.close();assert.equal(shown(),'');A.evaluate();assert.equal(shown(),'Plex,Plexamp');
type('jel');assert.equal(shown(),'Jellyfin');
type('j');assert.equal(shown(),'');type('zzz');assert.equal(shown(),'');

/* Nothing matched is announced, not the suggestion that was highlighted. */
type('ple');A.goto(1);type('plez');assert.equal(A.status.textContent,'No results found');

/* The input stops pointing at the suggestion that was highlighted. */
type('ple');A.goto(1);assert.ok(input.hasAttribute('aria-activedescendant'));type('plez');assert.equal(input.hasAttribute('aria-activedescendant'),false);

/* Spaces alone count as an empty box. */
type('ple');type('   ');assert.equal(shown(),'');

/* A term put in the box by code does not inherit the previous suggestions. */
type('ple');A.close();input.value='zzz';A.evaluate();assert.equal(shown(),'');
type('ple');input.value='zzz';A.evaluate();assert.equal(shown(),'');

/* A new suggestion list loaded while the box has focus does not keep chips from the old one. */
const populate=src.match(/^function populateAutoComplete\(after\) \{\n[\s\S]*?\n\}/m);assert.ok(populate,'populateAutoComplete exists');
for(const other of ['inlineSearchAwesomplete','searchBoxAwesomplete']){
 const idle={close(){}};
 Object.assign(ctx,{searchBoxAwesomplete:idle,inlineSearchAwesomplete:idle,awesompleteSearch(){},postNoSpin:(d,cb)=>cb({autocomplete:['Plex','Plexamp','Jellyfin']})});
 ctx[other]=A;vm.runInContext(populate[0],ctx);ctx.populateAutoComplete();
 type('plex');type('plexz');assert.equal(shown(),'Plex,Plexamp');
 let closedByList=null;const list=Object.getOwnPropertyDescriptor(Object.getPrototypeOf(A),'list').set;
 Object.defineProperty(A,'list',{configurable:true,set(v){list.call(A,v);closedByList=!A.opened}});
 document.activeElement=input;ctx.postNoSpin=(d,cb)=>cb({autocomplete:['Sonarr']});ctx.populateAutoComplete();
 document.activeElement=null;delete A.list;assert.equal(closedByList,true,other);
 A.list=['Plex','Plexamp','Jellyfin'];A.minChars=2;
}

/* Clearing the search forgets the suggestions, even when the next term is pasted whole. */
const fn=name=>{const m=src.match(new RegExp('^function '+name+'\\(\\) \\{\\n[\\s\\S]*?\\n\\}','m'));assert.ok(m,name+' exists');return m[0]};
boxes['#caInlineSearchBox']=input;
Object.assign(ctx,{data:{},inlineSearchAwesomplete:A,searchBoxAwesomplete:null});
for(const name of ['hideSortIcons','caLeaveDockerMode','caSyncSearchFilterCollapsed','caSyncHomeSearchSubtitle'])ctx[name]=()=>{};
vm.runInContext(fn('caForgetSuggestions')+'\n'+fn('clearSearchBox'),ctx);
type('ple');ctx.clearSearchBox();assert.equal(input.value,'');type('qqqq');assert.equal(shown(),'');

/* A menu click during a search closes the strip with a blank box, so nothing reopens it. */
type('ple');let atClose=null;input.addEventListener('awesomplete-close',()=>{atClose=input.value});
ctx.caForgetSuggestions();assert.equal(A.opened,false);assert.equal(A.ul.children.length,0);assert.equal(atClose,'');

/* The menu paths that blank the box without clearSearchBox forget them too. */
const clicks=fs.readFileSync(root+'/javascript/clickHandlers.js','utf8');
assert.equal((clicks.match(/\$\("#searchBox"\)\.val\(""\);\s+data\.committedSearchFilter = "";\s+caForgetSuggestions\(\);/g)||[]).length,2);
console.log('PASS: suggestions stay when nothing matches and reset below the minimum length');
