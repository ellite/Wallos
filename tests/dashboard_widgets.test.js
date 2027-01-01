const { test } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const path = require('node:path');
const source = fs.readFileSync(path.join(__dirname, '../scripts/dashboard.js'), 'utf8');

function dashboardEditor() {
  const ready = [], history = {};
  const checkbox = { defaultChecked: true, checked: true, focus() {} };
  const hiddenCheckbox = { ...checkbox, defaultChecked: false, checked: false };
  const move = { setAttribute() {} };
  const rows = [
    { dataset: { widgetId: 'upcoming' }, querySelector: selector => selector === 'input[type="checkbox"]' ? checkbox : move },
    { dataset: { widgetId: 'ai' }, querySelector: selector => selector === 'input[type="checkbox"]' ? hiddenCheckbox : move },
  ];
  const list = {
    children: rows.slice(),
    append(...items) { this.children = items; },
    querySelector: () => checkbox,
    addEventListener() {},
  };
  const edit = {
    hidden: true,
    setAttribute() {},
    addEventListener(_, handler) { this.click = handler; },
    focus() {},
  };
  const fields = { disabled: false };
  const status = { textContent: '' };
  const controls = {
    '.dashboard-widget-list': list,
    fieldset: fields,
    '[data-cancel]': { addEventListener() {} },
    '[type="submit"]': {},
    '[role="status"]': status,
  };
  const form = {
    hidden: true,
    querySelector: selector => controls[selector],
    addEventListener(_, handler) { this.submit = handler; },
    reset() {
      checkbox.checked = checkbox.defaultChecked;
      hiddenCheckbox.checked = hiddenCheckbox.defaultChecked;
    },
  };
  let sent;
  vm.runInNewContext(source, {
    document: {
      addEventListener(_, handler) { ready.push(handler); },
      getElementById: id => id === 'dashboard-widget-editor' ? form : edit,
      querySelectorAll: () => [],
    },
    window: {
      addEventListener(name, handler) { history[name] = handler; },
      location: { reload() {} },
    },
    fetch: async (_, options) => {
      sent = JSON.parse(options.body);
      return { ok: true, json: async () => ({ success: true }) };
    },
  });

  ready.forEach(handler => handler());
  return {
    checkbox, hiddenCheckbox, list, form, edit, history,
    async save() {
      await form.submit({ preventDefault() {} });
      return sent;
    },
  };
}

const saved = { widgets: [
  { widget_id: 'upcoming', enabled: true },
  { widget_id: 'ai', enabled: false },
] };

test('reopening after history restores checkbox values uses the server-rendered preferences', async () => {
  const editor = dashboardEditor();
  // The browser may restore checked values after the page has been initialized.
  editor.checkbox.checked = false;
  editor.hiddenCheckbox.checked = true;
  editor.edit.click();

  assert.deepEqual(await editor.save(), saved);
});

test('back-forward cache restoration closes the draft and opening resets order and visibility', async () => {
  const editor = dashboardEditor();
  editor.edit.click();
  editor.list.children.reverse();
  editor.checkbox.checked = false;
  editor.hiddenCheckbox.checked = true;

  editor.history.pageshow({ persisted: true });
  assert.equal(editor.form.hidden, true);

  editor.edit.click();
  assert.equal(editor.form.hidden, false);
  assert.deepEqual(await editor.save(), saved);
});
