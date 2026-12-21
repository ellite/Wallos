const { test } = require('node:test');
const assert = require('node:assert/strict');
const { execFileSync } = require('node:child_process');
const vm = require('node:vm');
const path = require('node:path');
const source = execFileSync('php', ['service-worker.php'], { cwd: path.join(__dirname, '..'), encoding: 'utf8' });

function worker() {
  const handlers = {}, puts = [], requests = [];
  const response = { ok: true, redirected: false, clone() { return this; } };
  const cache = { put: async (...args) => { puts.push(args); } };
  const context = {
    URL, self: { location: { origin: 'https://wallos.example' }, addEventListener: (event, handler) => { handlers[event] = handler; } },
    caches: { match: async () => null, open: async () => cache },
    fetch: async request => { requests.push(request); return response; },
  };
  vm.runInNewContext(source, context);
  function dispatch(url, method = 'GET') {
    let intercepted = false, result;
    handlers.fetch({ request: { url, method }, respondWith: promise => { intercepted = true; result = promise; } });
    return { intercepted, result };
  }
  return { dispatch, puts, requests, response };
}

for (const url of ['chrome-extension://extension-id/content.js', 'moz-extension://extension-id/content.js',
  'data:text/plain,hello', 'file:///tmp/logo.png', 'https://external.example/logo.png']) {
  test(`worker leaves ${url} to the browser (#1322)`, () => {
    const state = worker();
    assert.equal(state.dispatch(url).intercepted, false);
    assert.equal(state.puts.length, 0);
    assert.equal(state.requests.length, 0);
  });
}
for (const url of ['https://wallos.example/index.php', 'https://wallos.example/scripts/paid-actions.js']) {
  test(`same-origin resource still loads and caches: ${url}`, async () => {
    const state = worker();
    const request = state.dispatch(url);
    assert.equal(request.intercepted, true);
    assert.equal(await request.result, state.response);
    await new Promise(resolve => setImmediate(resolve));
    assert.equal(state.requests.length, 1);
    assert.equal(state.puts.length, 1);
  });
}
test('worker does not intercept writes', () => {
  assert.equal(worker().dispatch('https://wallos.example/endpoints/subscription/mark_paid.php', 'POST').intercepted, false);
});
