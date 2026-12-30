const {test} = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const source = fs.readFileSync(__dirname + '/../scripts/subscriptions.js', 'utf8');

function setup(id = 'notify_days_select') {
  const documentEvents = {}, windowEvents = {}, fontEvents = {};
  let resize;
  const document = {activeElement:null, addEventListener:(k,fn)=>documentEvents[k]=fn,
    fonts:{ready:Promise.resolve(),addEventListener:(k,fn)=>fontEvents[k]=fn}};
  const element = () => ({dataset:{}, handlers:{}, setAttribute(k,v){this[k]=v;}, getAttribute(k){return this[k];},
    addEventListener(k,fn){this.handlers[k]=fn;}, focus(){document.activeElement=this;},
    remove(){this.parentElement.children.splice(this.parentElement.children.indexOf(this),1);}});
  const options = [-1,0,1,7,180].map(value => Object.assign(element(), {
    dataset:{value:String(value)}, hasAttribute:k=>k==='data-none' && value===-1,
    querySelector:()=>({textContent:value===-1?'Default from settings':`${value} days before`})
  }));
  const list = Object.assign(element(), {children:[...options], hidden:true, scrollTop:200,
    appendChild(row){const index=this.children.indexOf(row); if(index>=0)this.children.splice(index,1); this.children.push(row); row.parentElement=this;},
    querySelectorAll(selector){return selector.includes('role=') ? this.children.filter(o=>o.dataset.value!==undefined) : selector.includes('group') ? this.children.filter(o=>o.className==='notify-days-group') : this.children;},
    querySelector(selector){if(selector==='li[data-none]')return options[0];
      if(selector==="li[role='option']")return this.children.find(o=>o.dataset.value!==undefined);
      if(selector==="li[aria-selected='true']")return this.children.find(o=>o['aria-selected']==='true');
      if(selector==='li')return this.children[0];
      const o=options.find(o=>selector.includes(`"${o.dataset.value}"`));
      return selector.includes('.multi-select-name') ? o.querySelector() : o;}
  });
  options.forEach(o=>o.parentElement=list);
  const input={value:'-1'}, toggle=element();
  const label={textContent:'',clientWidth:1000,get scrollWidth(){return this.textContent.length*10;}};
  const classes=new Set();
  const wrapper={dataset:{selectedLabel:'Selected ({n})',otherLabel:'Other options',countLabel:'{n} selected'},
    classList:{add:v=>classes.add(v),remove:v=>classes.delete(v),contains:v=>classes.has(v)},
    contains:t=>t===toggle||list.children.includes(t),
    querySelector:s=>({'.multi-select-options':list,'.multi-select-toggle':toggle,"input[type='hidden']":input,'.multi-select-label':label})[s]};
  document.createElement=()=>element();
  document.querySelector=()=>wrapper;
  const context={document,window:{innerWidth:1000,addEventListener:(k,fn)=>windowEvents[k]=fn},
    ResizeObserver:class {constructor(fn){resize=fn;}observe(){}},};
  vm.runInNewContext(source.slice(0,source.indexOf('function resetForm()')),context);
  return {c:context,options,list,input,label,toggle,wrapper,document,windowEvents,fontEvents,resize:()=>resize()};
}
const event=key=>({key,preventDefault(){},stopPropagation(){}});
const order=list=>list.children.filter(o=>o.dataset.value!==undefined).map(o=>o.dataset.value);

test('summary uses full labels, longest fitting prefix and localized narrow count with full accessibility',()=>{
  const {c,label,toggle,wrapper,input}=setup();
  c.setMultiSelection('notify_days_select',[180,0,7,7]);
  const full='0 days before, 7 days before, 180 days before';
  assert.equal(input.value,'0,7,180');
  assert.equal(label.textContent,full);
  label.clientWidth='0 days before, 7 days before +1'.length*10;
  c.refreshNotifyDaysSummary();
  assert.equal(label.textContent,'0 days before, 7 days before +1');
  label.clientWidth=170;
  c.refreshNotifyDaysSummary();
  assert.equal(label.textContent,'0 days before +2');
  wrapper.dataset.countLabel='已选 {n} 项'; label.clientWidth=90;
  c.refreshNotifyDaysSummary();
  assert.equal(label.textContent,'已选 3 项');
  assert.equal(toggle.title,full); assert.equal(toggle['aria-label'],full);
});

test('open pins default and sorted snapshot groups; click and keyboard never move rows until reopen',()=>{
  const {c,list,options,document,input,toggle}=setup();
  c.initMultiSelect('notify_days_select');
  c.setMultiSelection('notify_days_select',[180,7]);
  c.openMultiSelect('notify_days_select');
  assert.deepEqual(order(list),['-1','7','180','0','1']);
  assert.equal(list.scrollTop,0);
  const headings=list.children.filter(o=>o.className==='notify-days-group');
  assert.deepEqual(headings.map(o=>o.textContent),['Selected (2)','Other options']);
  assert.ok(headings.every(o=>o.tabIndex===undefined && o.role==='presentation'));
  assert.equal(document.activeElement,options[0]);
  list.handlers.keydown(event('ArrowDown'));
  assert.equal(document.activeElement,options[3]);
  list.handlers.keydown(event(' '));
  assert.equal(input.value,'180');
  list.handlers.click({target:{closest:()=>options[1]}});
  assert.equal(input.value,'0,180');
  assert.deepEqual(order(list),['-1','7','180','0','1']);
  c.openMultiSelect('notify_days_select');
  assert.deepEqual(order(list),['-1','7','180','0','1']);
  c.closeMultiSelect('notify_days_select'); list.scrollTop=190;
  toggle.handlers.click();
  assert.deepEqual(order(list),['-1','0','180','1','7']);
  assert.equal(list.scrollTop,0);
  c.setMultiSelection('notify_days_select',[-1]);
  c.closeMultiSelect('notify_days_select'); c.openMultiSelect('notify_days_select');
  assert.equal(list.children.filter(o=>o.className==='notify-days-group').length,0);
});

test('summary refreshes on resize, font readiness/loading and hidden-to-visible sizing',async()=>{
  const {c,label,windowEvents,fontEvents,resize}=setup();
  label.clientWidth=0; c.initMultiSelect('notify_days_select');
  c.setMultiSelection('notify_days_select',[0,7]);
  label.clientWidth=170; resize(); assert.equal(label.textContent,'0 days before +1');
  label.clientWidth=1000; windowEvents.resize(); assert.equal(label.textContent,'0 days before, 7 days before');
  label.clientWidth=170; await Promise.resolve(); assert.equal(label.textContent,'0 days before +1');
  label.clientWidth=1000; fontEvents.loadingdone(); assert.equal(label.textContent,'0 days before, 7 days before');
});

test('other multiselects retain original order, labels and opening focus',()=>{
  const {c,list,label,options,document}=setup('category_select');
  c.initMultiSelect('category_select'); c.setMultiSelection('category_select',[180,7]);
  c.openMultiSelect('category_select');
  assert.deepEqual(order(list),['-1','0','1','7','180']);
  assert.equal(label.textContent,'180 days before, 7 days before');
  assert.equal(document.activeElement,options[3]);
});

test('all selected has no empty other group, and absent labels use English fallback',()=>{
  const {c,list,wrapper,label}=setup();
  wrapper.dataset={};
  c.setMultiSelection('notify_days_select',[180,1,7,0]);
  c.openMultiSelect('notify_days_select');
  assert.deepEqual(order(list),['-1','0','1','7','180']);
  assert.deepEqual(list.children.filter(o=>o.className==='notify-days-group').map(o=>o.textContent),['Selected (4)']);
  label.clientWidth=100; c.refreshNotifyDaysSummary();
  assert.equal(label.textContent,'4 selected');
  label.clientWidth=50; c.refreshNotifyDaysSummary();
  assert.equal(label.textContent,'✓ 4');
});

test('legacy 365 stays visible and omitted until replaced, including by Default',()=>{
  const {c,options,label,toggle}=setup();
  const field='notify_days_list';
  function payload(){
    const data=new FormData();
    data.set(field,''); // Include the hidden field as the browser would.
    c.setNotifyDaysFormData(data);
    return data.get(field);
  }
  const load=days=>c.setMultiSelection('notify_days_select',[days]);
  load(365);
  c.openMultiSelect('notify_days_select');
  assert.equal(label.textContent,'365 days before');
  assert.equal(toggle['aria-label'],label.textContent);
  assert.equal(options[0]['aria-selected'],'false');
  assert.equal(payload(),null);
  c.toggleMultiOption('notify_days_select',options[0]);
  assert.equal(payload(),'[-1]');
  load('365');
  c.toggleMultiOption('notify_days_select',options[3]);
  assert.equal(payload(),'[7]');
  load(365); load(180);
  assert.equal(payload(),'[180]');
  assert.equal(label.textContent,'180 days before');
});
