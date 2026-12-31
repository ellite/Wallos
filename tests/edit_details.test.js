const { test } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const path = require('node:path');
const source = fs.readFileSync(path.join(__dirname, '../scripts/subscription-details.js'), 'utf8');

function load(editor, hash = '') {
  const events = {};
  const context = {
    window: { location: { hash, href: '' }, history: { replaceState: () => { context.window.location.hash = ''; } } },
    document: { querySelector: () => null, addEventListener: (name, handler) => { events[name] = handler; } },
    openEditSubscription: editor,
  };
  vm.runInNewContext(source, context);
  context.closeSubscriptionDetails = () => { context.closed = true; };
  vm.runInNewContext('currentDetailsId = 17', context);
  return { context, events };
}

test('editing details from the list closes the popup and opens the selected subscription', () => {
  let edited;
  const { context } = load((event, id) => { edited = id; });
  context.editFromDetails({});
  assert.equal(context.closed, true);
  assert.equal(edited, 17);
});

test('dashboard and calendar hand off to the subscriptions editor once', () => {
  const { context } = load();
  context.editFromDetails({});
  assert.equal(context.window.location.href, 'subscriptions.php#edit-17');
  const edited = [];
  const list = load((event, id) => edited.push(id), '#edit-17');
  list.events.DOMContentLoaded({});
  assert.deepEqual(edited, [17]);
  assert.equal(list.context.window.location.hash, '');
});

test('other page fragments are ignored', () => {
  for (const hash of ['', '#edit-0', '#edit-17oops', '#other']) {
    const { events } = load(() => assert.fail('unexpected edit'), hash);
    events.DOMContentLoaded({});
  }
});
