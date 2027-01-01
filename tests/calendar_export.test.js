// Run with: node --test tests/calendar_export.test.js
const test = require('node:test');
const assert = require('node:assert');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const source = fs.readFileSync(path.join(__dirname, '..', 'scripts', 'calendar.js'), 'utf8');

function exportUrl(href) {
  const elements = {
    icalToken: { value: 'abc123' },
    iCalendarUrl: { value: '' },
    subscriptions_calendar: { classList: { add() {} } },
  };
  const context = vm.createContext({
    window: { location: { href } },
    document: { getElementById: id => elements[id] },
  });
  vm.runInContext(source, context);
  context.showExportPopup();
  return elements.iCalendarUrl.value;
}

test('the calendar export link is the same in every month and period', () => {
  const base = 'https://wallos.example/sub/';
  const expected = `${base}api/subscriptions/get_ical_feed.php?token=abc123`;

  for (const query of ['', '?month=2&year=2027', '?period=1', '?month=2&year=2027#top']) {
    assert.strictEqual(exportUrl(`${base}calendar.php${query}`), expected);
  }
});
