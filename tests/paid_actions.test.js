const { test } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const path = require('node:path');
const source = fs.readFileSync(path.join(__dirname, '../scripts/paid-actions.js'), 'utf8');

for (const action of ['markAsPaid', 'unmarkPaid']) {
  for (const page of ['subscriptions', 'dashboard', 'calendar']) {
    test(`${action} saves and refreshes on ${page}`, async () => {
      let request, refresh, reloads = 0;
      const errors = [], successes = [];
      const context = {
        fetch: async (url, options) => { request = { url, options }; return { ok: true, json: async () => ({ success: true, id: 17, message: 'Saved' }) }; },
        window: { csrfToken: 'csrf', location: { reload: () => reloads++ } },
        showSuccessMessage: message => successes.push(message),
        showErrorMessage: message => errors.push(message),
        translate: key => key,
      };
      if (page === 'subscriptions') context.fetchSubscriptions = (...args) => { refresh = args; };
      vm.runInNewContext(source, context);
      const event = { stopPropagation() {}, preventDefault() {} };
      context[action](event, 17);
      await new Promise(resolve => setImmediate(resolve));
      const endpoint = action === 'markAsPaid' ? 'mark_paid' : 'unmark_paid';
      assert.equal(request.url, `endpoints/subscription/${endpoint}.php`);
      assert.equal(request.options.method, 'POST');
      assert.equal(request.options.headers['X-CSRF-Token'], 'csrf');
      assert.deepEqual(JSON.parse(request.options.body), { id: 17 });
      assert.equal(reloads, page === 'subscriptions' ? 0 : 1);
      if (refresh) assert.deepEqual(refresh, [17, event, endpoint]);
      assert.deepEqual(successes, ['Saved']);
      assert.deepEqual(errors, []);
    });
  }
  for (const failure of ['HTTP', 'application', 'network']) {
    test(`${action} reports ${failure} failure without refreshing`, async () => {
      const errors = [];
      const context = {
        fetch: async () => {
          if (failure === 'network') throw new Error('offline');
          return { ok: failure !== 'HTTP', json: async () => ({ success: false, message: 'refused' }) };
        },
        window: { csrfToken: 'csrf', location: { reload: () => assert.fail('must not reload') } },
        showSuccessMessage: () => assert.fail('must not succeed'),
        showErrorMessage: message => errors.push(message), translate: key => key,
      };
      vm.runInNewContext(source, context);
      context[action]({ stopPropagation() {}, preventDefault() {} }, 17);
      await new Promise(resolve => setImmediate(resolve));
      assert.equal(errors.length, 1);
    });
  }
}

const incomeActionEndpoints = {
  markIncomeReceived: 'mark_received',
  unmarkIncomeReceived: 'unmark_received',
  renewIncomeAction: 'renew',
};

for (const action of Object.keys(incomeActionEndpoints)) {
  for (const page of ['income', 'dashboard', 'calendar']) {
    test(`${action} saves and refreshes on ${page}`, async () => {
      let request, refresh, reloads = 0;
      const errors = [], successes = [];
      const context = {
        fetch: async (url, options) => { request = { url, options }; return { ok: true, json: async () => ({ success: true, id: 23, message: 'Saved' }) }; },
        window: { csrfToken: 'csrf', location: { reload: () => reloads++ } },
        showSuccessMessage: message => successes.push(message),
        showErrorMessage: message => errors.push(message),
        translate: key => key,
      };
      if (page === 'income') context.fetchIncomes = (...args) => { refresh = args; };
      vm.runInNewContext(source, context);
      const event = { stopPropagation() {}, preventDefault() {} };
      context[action](event, 23);
      await new Promise(resolve => setImmediate(resolve));
      const endpoint = incomeActionEndpoints[action];
      assert.equal(request.url, `endpoints/income/${endpoint}.php`);
      assert.equal(request.options.method, 'POST');
      assert.equal(request.options.headers['X-CSRF-Token'], 'csrf');
      assert.deepEqual(JSON.parse(request.options.body), { id: 23 });
      assert.equal(reloads, page === 'income' ? 0 : 1);
      if (refresh) assert.deepEqual(refresh, [23, event, endpoint]);
      assert.deepEqual(successes, ['Saved']);
      assert.deepEqual(errors, []);
    });
  }
}
