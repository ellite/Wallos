const { test } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const source = fs.readFileSync(path.join(__dirname, '../scripts/subscriptions.js'), 'utf8');

test('a new subscription starts on the local day near midnight', () => {
  const previous = process.env.TZ;
  try {
    for (const [zone, instant] of [['America/New_York', '2027-01-16T02:00:00Z'], ['Asia/Tokyo', '2027-01-14T18:00:00Z']]) {
      process.env.TZ = zone;
      const start = {};
      const element = { classList: { add() {} }, addEventListener() {} };
      const context = {
        Date: class extends Date {
          constructor() { super(instant); }
        },
        document: {
          querySelector: selector => selector === '#start_date' ? start : element,
          getElementById: () => element,
          querySelectorAll: () => [],
          addEventListener() {},
        },
        window: { addEventListener() {} },
      };
      vm.runInNewContext(source, context);
      context.resetForm = () => {};
      context.addSubscription();
      assert.equal(start.value, '2027-01-15', zone);
    }
  } finally {
    if (previous === undefined) delete process.env.TZ;
    else process.env.TZ = previous;
  }
});
