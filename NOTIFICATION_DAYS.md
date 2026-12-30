# Subscription notification days

SQLite stores only `subscriptions.notify_days_before TEXT NOT NULL DEFAULT '[-1]'`:
normalized, sorted, unique JSON integers. `[-1]` uses the global setting, `[0]`
means due today, and `[0,3,7]` selects multiple reminders. There is no physical
`notify_days_list` column. Existing UI and notification enable/disable flags stay unchanged.

Web/API responses (including MCP clients using the API) and JSON export still
return an integer `notify_days_before` (first sorted day) and `notify_days_list`
(an array for multiple days, otherwise null). On write a non-null array wins;
an explicit scalar resets a multiple selection; omission preserves it on edit.
New form/API selections accept -1 alone or unique integers 0–180. JSON imports
also preserve historical nonnegative integer scalars, including 365. Invalid
values fail instead of being truncated. Legacy null uses the pre-conversion
helper's global fallback, `[-1]`.

Migration `000080_notify_days_json.php` handles both the official scalar schema
and deployed dual-field databases, including those already marked with
`000079_notify_days.php`. The experimental 000079 file is absent from this
standalone checkout; deployed migration records need no changes. Conversion
uses a savepoint, validates all rows before changing schema, and can run again.
SQLite 3.35+ uses rename/add/drop columns. Older supported SQLite versions
rebuild the table while preserving its constraints, indexes and triggers;
foreign_keys must be OFF before starting that older-version migration (SQLite
cannot change it inside the migration runner's transaction).

Cron checks each selected calendar day, including day zero, and ignores past
payments. Both calendar exporters keep their existing single-alarm behavior,
using the first sorted day and their previous global/day-zero fallback rules.
