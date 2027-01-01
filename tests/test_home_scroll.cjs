const { assert } = require('./chatty.cjs');
const fs = require('node:fs');
const vm = require('node:vm');
const source = fs.readFileSync(__dirname + '/../source/community.applications/usr/local/emhttp/plugins/community.applications/javascript/helpers.js', 'utf8');
const fn = source.match(/function caInitHomeScroll\(\) \{[\s\S]*?\n\}/)[0];
const requests = [], timers = [], rows = [];
const win = {};
function wrap(row) {
 return {
  attr(k,v) { if (v === undefined) return row.attrs[k]; row.attrs[k] = v; return this; },
  data(k,v) { if (v === undefined) return row.data[k]; row.data[k] = v; return this; },
  removeAttr(k) { delete row.attrs[k]; return this; },
  off() { return this; }, on(name, cb) { row.handler = cb; return this; },
  children() {return {length:row.cards.length, first() {return {outerWidth() {return row.width;}};}, remove() {row.cards = [];}};},
  before(html) {row.parent.cards.push(...JSON.parse(html)); assert.ok(row.parent.cards.length<=12, 'DOM never exceeds twelve cards');},
  find() { return {fitText() {}}; }
 };
}
const context = {
 tr(text) { return text; },
 window: win, document: {documentElement: {contains: row => row.attached}, createElement() {return {style:{setProperty(k,v){this[k]=v;}},setAttribute(){},getBoundingClientRect(){
 const row=this.parent, state=row.data.homeWindow;
 const start=this.className.includes('Before') ? 0 : (state.start+state.count)*row.width;
 const width=parseFloat(this.style.flex.split(' ')[2]);
 return {left:start-row.scrollLeft,right:start-row.scrollLeft+width};
 }};}},
 $(value) {
  if (typeof value === 'string') return {each(cb) { rows.forEach(row => cb.call(row)); return this; }, off() { return this; }};
  return wrap(value);
 },
 postNoSpin(options, callback) { const req = {options, callback}; requests.push(req); return {always(cb) {req.always = cb;}}; },
 setTimeout(cb) { timers.push(cb); }, caHandleForeignFeedUpdate() {context.stale = true;}
};
function row(section, total) {return {attrs: {'data-home-total':total,'data-home-section':section,'data-home-generation':'g'}, data:{},style:{},getBoundingClientRect(){return {left:0};},clientLeft:0,width:100,clientWidth:500,scrollLeft:0,attached:true,cards:[0,1,2,3,4,5],insertBefore(el){el.parent=this;},appendChild(el){el.parent=this;}};}
function scroll(row, first) {row.scrollLeft=first*row.width;row.handler();}
function respond(req, total=1000) {
 const start=req.options.offset, end=Math.min(total,start+req.options.limit);
 req.callback({display:JSON.stringify(Array.from({length:end-start},(_,i)=>start+i)),offset:end,total});req.always();
 while(timers.length) timers.shift()();
}
rows.push(row('random',1000),row('onlynew',1000));
vm.runInNewContext(fn,context);context.caInitHomeScroll();
assert.equal(requests.length,0,'Initial six suffice until scrolling approaches edge');
scroll(rows[0],2);scroll(rows[0],3);
assert.equal(requests.length,1,'One pending request per row');
scroll(rows[1],2);assert.equal(requests.length,2,'Rows load independently');
respond(requests[0]);respond(requests[1]);
assert.equal(rows[0].cards.length,12, 'the first answer fills the row to twelve cards');
for (let first=10;first<=980;first+=10) {
 scroll(rows[0],first);respond(requests.at(-1));
 assert.ok(rows[0].cards.includes(first),'Forward scrolling renders visible card');
 assert.equal(rows[0].cards.length,12, `the row still has twelve cards after scrolling to card ${first}`);
 const state=rows[0].data.homeWindow;
 assert.equal(parseFloat(state.before.style.flex.split(' ')[2])+parseFloat(state.after.style.flex.split(' ')[2])+state.count*100,100000,'Spacers preserve full scroll width');
}
scroll(rows[0],200);respond(requests.at(-1));
assert.ok(rows[0].cards.includes(200),'Backwards scrollbar jump refetches evicted cards');
scroll(rows[0],0);
const leftSpacer=rows[0].data.homeWindow.before;
assert.equal(parseFloat(leftSpacer.style['--ca-loading-x'])+leftSpacer.getBoundingClientRect().left,250,'Backward jump also keeps loading label visible');
respond(requests.at(-1));
assert.deepEqual(rows[0].cards,Array.from({length:12},(_,i)=>i),'Can return to first cards');
scroll(rows[0],400);const obsolete=requests.at(-1);scroll(rows[0],800);
const rightSpacer=rows[0].data.homeWindow.after;
assert.equal(parseFloat(rightSpacer.style['--ca-loading-x'])+rightSpacer.getBoundingClientRect().left,250,'Loading label stays centered in visible blank area during in-flight jump');
assert.equal(rightSpacer.style['--ca-loading-width'],'500px', 'the loading label is as wide as the visible row');
respond(obsolete);assert.ok(!rows[0].cards.includes(400),'In-flight jump drops obsolete window');
respond(requests.at(-1));assert.ok(rows[0].cards.includes(800), 'the cards at the final position of the jump are drawn');
scroll(rows[0],995);respond(requests.at(-1));
assert.equal(rows[0].cards.at(-1),999,'Final cards are reachable');
const completed=requests.length;rows[0].handler();assert.equal(requests.length,completed,'No request loop at end');
rows[0].width=120;win.handler();assert.equal(rows[0].style.maxWidth,'720px','Resize remeasures six-card viewport cap');
if(requests.length>completed) respond(requests.at(-1));
scroll(rows[0],100);const late=requests.at(-1);const previous=rows[0].cards.slice();rows[0].attached=false;respond(late);
assert.deepEqual(rows[0].cards,previous,'Detached rows ignore responses');
scroll(rows[1],100);requests.at(-1).always();const failedCount=requests.length;
rows[1].handler();assert.equal(requests.length,failedCount+1,'Failed requests can retry');
requests.at(-1).callback({stale:true});requests.at(-1).always();
assert.equal(context.stale,true, 'a stale answer is passed to the reload notice');const staleCount=requests.length;rows[1].handler();assert.equal(requests.length,staleCount, 'a stale row asks for nothing more');
// Another tab installs or removes an app that the row leaves out, so the row gets shorter or longer.
for (const [before, after] of [[20,19], [20,21], [40,32]]) {
 const changed=row('topPlugins',before);rows.push(changed);context.caInitHomeScroll();
 // A browser does not scroll past the end of what is drawn.
 let position=0;
 const drawn=()=>{const state=changed.data.homeWindow;return changed.cards.length*100+[state.before,state.after].reduce((sum,el)=>sum+parseFloat(el.style.flex.split(' ')[2]),0);};
 Object.defineProperty(changed,'scrollLeft',{get:()=>Math.min(position,Math.max(0,drawn()-500)),set:value=>{position=value;}});
 scroll(changed,before-5);
 let answers=0;
 while(changed.attrs['aria-busy']&&answers<5) {answers++;respond(requests.at(-1),after);}
 assert.ok(answers<5,`A row that goes from ${before} to ${after} apps stops asking`);
 assert.equal(changed.data.homeWindow.total,after,'The row takes over its new length');
 const first=Math.min(before,after)-5;
 assert.ok(changed.cards.includes(first),'The visible cards are drawn without another scroll');
 scroll(changed,after-5);if(changed.attrs['aria-busy'])respond(requests.at(-1),after);
 assert.equal(changed.cards.at(-1),after-1,'The last app of the changed row is reachable');
}
console.log('Home virtualization assertions passed (1000-card cohort, forward/backward/jumps/resize)');
