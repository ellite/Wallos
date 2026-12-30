const {test} = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const source = fs.readFileSync(__dirname + '/../scripts/subscriptions.js', 'utf8');
function setup() {
  const documentEvents = {};
  const document = {addEventListener(name, fn) {documentEvents[name] = fn;},
    createElement: () => ({setAttribute(){}})};
  function events(target) {
    target.handlers = {};
    target.addEventListener = (name, fn) => target.handlers[name] = fn;
    target.focus = () => document.activeElement = target;
    return target;
  }
  const options = [-1,0,1,7,180].map(value => events({dataset:{value:String(value)},
    hasAttribute: key => key === 'data-none' && value === -1,
    setAttribute(key,value) {this[key]=value;},
    getAttribute(key) {return this[key];},
    querySelector: () => ({textContent:'day '+value})}));
  const label = {}, input = {value:'-1'}, toggle = events({setAttribute(k,v){this[k]=v;}});
  const list = events({querySelectorAll:selector=>selector === '.notify-days-group' ? [] : options,
    appendChild(option) {if (!option.dataset) return;const index=options.indexOf(option);if(index>=0)options.splice(index,1);options.push(option);},querySelector(selector) {
    if (selector === "li[aria-selected='true']") return options.find(o => o["aria-selected"] === "true");
    if (selector === "li" || selector === "li[role='option']") return options[0];
    if (selector === 'li[data-none]') return options[0];
    const option = options.find(o => selector.includes('"'+o.dataset.value+'"'));
    return selector.includes('.multi-select-name') ? option.querySelector() : option;
  }});
  options.forEach(o => o.parentElement=list);
  const classes = new Set();
  const wrapper = {dataset:{}, contains: target => target === toggle || options.includes(target),
    classList:{add:v=>classes.add(v),remove:v=>classes.delete(v),contains:v=>classes.has(v)}, querySelector(selector) {
    return ({'.multi-select-options':list,'.multi-select-toggle':toggle,"input[type='hidden']":input,'.multi-select-label':label})[selector];
  }};
  const checkbox = {checked:true};
  document.querySelector = selector => selector === '#notifications' ? checkbox : selector === '#notify_days_toggle' ? toggle : wrapper;
  const context = {window:{innerWidth:1000,addEventListener(){}},document};
  vm.runInNewContext(source.slice(0, source.indexOf('function resetForm()')),context);
  return {context,options,input,label,toggle,list,document,documentEvents,checkbox};
}
test('notification multiselect default, touch selection and last deselect',()=>{
  const {context:c,options:o,input,label,toggle}=setup();
  c.setMultiSelection('notify_days_select',[-1]);
  c.toggleMultiOption('notify_days_select',o[3]);
  assert.equal(input.value,'7');
  c.toggleMultiOption('notify_days_select',o[1]);
  assert.equal(input.value,'0,7');
  assert.equal(toggle['aria-label'],label.textContent);
  c.toggleMultiOption('notify_days_select',o[0]);
  assert.equal(input.value,'-1');
  c.toggleMultiOption('notify_days_select',o[4]);
  c.toggleMultiOption('notify_days_select',o[4]);
  assert.equal(input.value,'-1');
});

test('notification dropdown keyboard, outside close and disabled state',()=>{
  const {context:c, options, toggle, list, document, documentEvents, checkbox}=setup();
  c.initMultiSelect('notify_days_select');
  const event = key => ({key,preventDefault(){},stopPropagation(){}});
  toggle.handlers.keydown(event('ArrowDown'));
  assert.equal(list.hidden,false);
  assert.equal(document.activeElement,options[0]);
  list.handlers.keydown(event('ArrowDown'));
  list.handlers.keydown(event(' '));
  assert.equal(options[1]['aria-selected'],'true');
  list.handlers.keydown(event('Escape'));
  assert.equal(list.hidden,true);
  assert.equal(document.activeElement,toggle);
  toggle.handlers.click();
  documentEvents.mousedown({target:{}});
  assert.equal(list.hidden,true);
  checkbox.checked=false;
  c.toggleNotificationDays();
  assert.equal(toggle.disabled,true);
  c.openMultiSelect('notify_days_select');
  assert.equal(list.hidden,true);
});
