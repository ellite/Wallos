const test = require('node:test');
const assert = require('node:assert');
const fs = require('node:fs');
const path = require('node:path');

const source = fs.readFileSync(path.join(__dirname, '..', 'scripts', 'subscription-details.js'), 'utf8');
const block = source.slice(source.indexOf('function detailsShiftCycles'), source.indexOf('function detailsAddChip'));

function load(today) {
  class FakeDate extends Date {
    constructor(...args) {
      if (args.length) super(...args); else super(today + 'T12:00:00');
    }
  }
  return new Function('Date', block + '\nreturn { detailsBillingPeriod, detailsProgressPercentage, detailsIsPaidThisCycle, detailsToday };')(FakeDate);
}

const day = date => [date.getFullYear(), date.getMonth() + 1, date.getDate()].map(n => String(n).padStart(2, '0')).join('-');

test('the details popup uses the same billing periods as the server', () => {
  const cases = [
    ['2027-02-28', 3, 1, '2027-01-31', '2027-02-10', '2027-01-31', '2027-02-28'],
    ['2027-03-31', 3, 1, '2027-01-31', '2027-03-01', '2027-02-28', '2027-03-31'],
    ['2027-04-15', 3, 1, null, '2027-01-20', '2027-01-15', '2027-02-15'],
    ['2027-02-01', 3, 1, null, '2027-03-05', '2027-01-01', '2027-02-01'],
    ['2029-02-28', 4, 1, '2028-02-29', '2028-06-01', '2028-02-29', '2029-02-28'],
    ['2027-03-20', 2, 2, null, '2027-03-10', '2027-03-06', '2027-03-20'],
  ];
  for (const [next_payment, cycle, frequency, anchor_date, today, start, end] of cases) {
    const api = load(today);
    const period = api.detailsBillingPeriod({ next_payment, cycle, frequency, anchor_date }, api.detailsToday());
    assert.deepStrictEqual([day(period.start), day(period.end)], [start, end], next_payment);
  }
});

test('progress and paid status across a short month', () => {
  const subscription = { next_payment: '2027-02-28', cycle: 3, frequency: 1, anchor_date: '2027-01-31', paid_at: '2027-01-31' };
  const api = load('2027-02-14');
  assert.strictEqual(api.detailsProgressPercentage(subscription), 50);
  assert.strictEqual(api.detailsIsPaidThisCycle(subscription), true);
  assert.strictEqual(api.detailsIsPaidThisCycle({ ...subscription, paid_at: '2027-01-30' }), false);
});
