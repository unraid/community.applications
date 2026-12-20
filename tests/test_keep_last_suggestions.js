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
const ctx={document,Document:El,Element:El,console,$:u=>({empty(){u.children=[]}})};ctx.self=ctx;ctx.window=ctx;vm.createContext(ctx);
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
console.log('PASS: suggestions stay when nothing matches and reset below the minimum length');
