# Детальна карта зв'язків та контрактів модуля «Прихід» (Wallos)

Цей документ описує точні зв'язки між базою даних, серверними включеннями (`includes/`), сторінками, AJAX/REST ендпоінтами, клієнтськими скриптами та CSS-класами.

---

## 1. Схема таблиць БД (`migrations/000073.php`)

### `incomes`
Повторює структуру `subscriptions` (після міграції `000072`), щоб усі хелпери розкладів та періодів працювали без адаптерів:
- `id INTEGER PRIMARY KEY AUTOINCREMENT`
- `name TEXT NOT NULL`
- `logo TEXT`, `logo_text_color TEXT DEFAULT NULL`, `logo_variant TEXT DEFAULT NULL`
- `price REAL NOT NULL`, `currency_id INTEGER`
- `next_payment DATE` — дата наступного (для `cycle` 1–4) або очікуваного (для `cycle = 5`) зарахування
- `cycle INTEGER` — `1` = щодня, `2` = щотижня, `3` = щомісяця, `4` = щороку, `5` = одноразово
- `frequency INTEGER` — інтервал (1..366; для `cycle = 5` нормалізується до `1`)
- `notes TEXT`, `url TEXT`
- `payment_method_id INTEGER` — первинний спосіб зарахування (`payment_methods.id`)
- `payer_user_id INTEGER` — первинний отримувач (`household.id`)
- `category_id INTEGER` — первинна категорія (`categories.id`)
- `folder_id INTEGER DEFAULT NULL` — папка (`folders.id`)
- `notify BOOLEAN DEFAULT 0`, `notify_days_before INTEGER DEFAULT -1`
- `inactive BOOLEAN DEFAULT 0`
- `user_id INTEGER` (`idx_incomes_user_id`, `idx_incomes_user_inactive_next`)
- `cancellation_date DATE DEFAULT NULL` — дата завершення дії джерела приходу
- `replacement_income_id INTEGER DEFAULT NULL` — посилання на `incomes.id`, яким замінено неактивне джерело
- `auto_renew BOOLEAN DEFAULT 1` — для `cycle` 1–4 означає автопродовження дати кроном; для `cycle = 5` означає автопідтвердження отримання при настанні `next_payment <= today`
- `start_date DATE DEFAULT NULL`
- `paid_at TEXT DEFAULT NULL` — ISO-дата (`YYYY-MM-DD`) фактичного підтвердження отримання у поточному циклі або для одноразового запису

### Додаткові таблиці та колонки
- `income_payers (id, income_id, payer_id, UNIQUE(income_id, payer_id))` — підтримує множинних отримувачів (розподіл суми порівну у статистиці, як у `subscription_payers`).
- `income_categories (id, income_id, category_id, UNIQUE(income_id, category_id))` — підтримує множинні категорії (розподіл суми порівну, як у `subscription_categories`).
- `total_yearly_income (id, user_id, date, cost, currency)` — історичні зрізи річного приходу, які записує `endpoints/cronjobs/storetotalyearlycost.php`.
- `user.budget_from_income INTEGER NOT NULL DEFAULT 0` — якщо `1`, ефективний місячний бюджет та бюджет періоду автоматично беруться з активного приходу користувача.

---

## 2. Потік даних у серверних розрахунках (`includes/`)

### `includes/upcoming_incomes.php`
- `isIncomeReceived($paidAt, $cycle, $frequency, $nextPayment, $autoRenew)`:
  - Якщо `(int)$cycle === 5`: повертає `true`, коли `!empty($paidAt)` **або** (`(int)$autoRenew === 1` і `$nextPayment <= today`).
  - Якщо `cycle` 1–4: викликає `isPaidThisCycle($paidAt, $cycle, $frequency, $nextPayment)` із `includes/list_subscriptions.php`.
- `get_upcoming_incomes($db, $userId, $limit)`: повертає найближчі активні очікувані надходження (включно з майбутніми або ще не отриманими одноразовими записами).
- `get_overdue_manual_incomes($db, $userId)`: повертає активні записи з `auto_renew = 0` та `next_payment < today` (або `<= today` для непідтверджених одноразових), які ще не позначені як отримані (`!isIncomeReceived(...)`) — виводяться на `index.php` у блоці «Очікують підтвердження надходження».

### `includes/stats_calculations.php` та `includes/stats_extra_calculations.php`
Формують змінні, доступні на `index.php` та `stats.php`:
- Базові метрики: `$incomes`, `$activeIncomes` (регулярні активні), `$oneTimeIncomesCount` (активні одноразові), `$inactiveIncomes`, `$totalIncomePerMonth`, `$totalIncomePerYear`, `$expectedIncomeThisMonth`, `$expectedIncomeThisPeriod`, `$totalIncomeInFullPeriod`, `$largestIncome`.
- Баланс (Cashflow):
  - `$netMonthlyBalance = $totalIncomePerMonth - $totalCostPerMonth`
  - `$netYearlyBalance = $totalIncomePerYear - $totalCostPerYear`
  - `$netPeriodBalance = $totalIncomeInFullPeriod - $totalCostInFullPeriod`
- Автобюджет (`$budgetFromIncome = !empty($userData['budget_from_income'])`):
  - `$effectiveMonthlyBudget = ($budgetFromIncome && $totalIncomePerMonth > 0) ? $totalIncomePerMonth : ($userData['budget'] ?? 0)`
  - `$effectivePeriodBudget = ($budgetFromIncome && $totalIncomeInFullPeriod > 0) ? $totalIncomeInFullPeriod : ($userData['period_budget'] ?? 0)`
- Додаткові метрики для графіків (`stats_extra_calculations.php`):
  - `$incomePerDay = $totalIncomePerMonth / 30`
  - `$cashflowProjectionLabels`, `$cashflowIncomePoints`, `$cashflowExpensePoints`, `$showCashflowComparisonGraph` — 12-місячний графік «Прихід vs Витрати» (`#cashflowComparisonChart` у `stats.php` + `scripts/stats.js`).
  - `$incomeCategoryDataPoints`, `$showIncomeCategoryGraph` — кругова діаграма «Прихід за категоріями» (`#incomeCategorySplitChart`).

---

## 3. Спільний попап деталей та клієнтські дії

1. **`includes/subscription_details_popup.php`**:
   - Експортує у `window.subscriptionLookups` спільні довідники (`categories`, `folders`, `members`, `paymentMethods`, `currencies`, `cycles`, `strings`, `subscriptionNames`, `incomeNames`).
   - На сторінках, де завантажені `$incomes` (`income.php`, `index.php`, `calendar.php`), записи передаються у JS через `window.incomesById` (або підтягуються/шукаються у `scripts/subscription-details.js`).
   - Містить кнопки дій у шапці ціни:
     - `#details-export-button` — експорт `.ics` (`exportCalendar` / `exportIncomeCalendar`)
     - `#details-renew-income-button` — кнопка **«Продовжити»** (`renewIncomeAction(e, id)`), показується для активного ручного регулярного приходу (`isIncome && !isOneTime && !auto_renew && !inactive`)
     - `#details-mark-paid-button` / `#details-unmark-paid-button` — перемикання оплати для витрат або отримання для приходу (`markIncomeReceived` / `unmarkIncomeReceived`).
2. **`scripts/paid-actions.js`**:
   - Містить 5 публічних функцій: `markAsPaid`, `unmarkPaid`, `markIncomeReceived`, `unmarkIncomeReceived`, `renewIncomeAction`.
   - На сторінці `income.php` (де визначено `window.fetchIncomes`) оновлює список через AJAX без перезавантаження сторінки; на `index.php` та `calendar.php` виконує `window.location.reload()`.

---

## 4. Ендпоінти AJAX та REST API

### Сесійні AJAX-ендпоінти (вимагають `loggedin` + `X-CSRF-Token` або `csrf_token`)
- `POST endpoints/income/add.php` — створення (`id` порожній) або редагування (`id` заданий) запису приходу; підтримує завантаження файлу логотипа або завантаження за URL + автогенерацію контрастного варіанта теми.
- `GET endpoints/income/get.php?id=<id>` — дані одного запису для форми редагування на `income.php`.
- `DELETE|POST endpoints/income/delete.php` — видалення запису, очищення `income_payers`/`income_categories` і логотипа.
- `POST endpoints/income/clone.php` — дублювання запису разом із категоріями та отримувачами.
- `POST endpoints/income/renew.php` — просування `next_payment` вперед на один цикл через `wallos_advance_payment(..., true)` для регулярного ручного приходу.
- `POST endpoints/income/mark_received.php` — встановлює `paid_at = YYYY-MM-DD` (для будь-якого циклу `1..5`).
- `POST endpoints/income/unmark_received.php` — очищає `paid_at = NULL` (а якщо це одноразовий запис із `auto_renew = 1` і датою в минулому, також перемикає `auto_renew = 0`, щоб статус реально став «Очікується»).
- `POST endpoints/income/exportcalendar.php` та `GET endpoints/income/getcalendar.php?id=<id>` — генерація `.ics` події.
- `GET endpoints/incomes/get.php` — фільтрація/пошук/сортування списку для `scripts/income.js` (повертає `incomes`, `folders`, `labels`, `icons`, `messages`).
- `POST endpoints/incomes/bulkedit.php` — масові операції над вибраними чекбоксами приходу.
- `GET endpoints/incomes/export.php` — JSON-масив для клієнтського експорту у JSON та CSV на `profile.php`.

### Зовнішні REST API ендпоінти (`api/income/`, параметр `api_key` або заголовок `Authorization: Bearer`)
- `GET api/income/get_incomes.php` — список записів приходу (фільтри `member`, `category`, `payment`, `state`, `disabled_to_bottom`, `convert_currency`).
- `GET api/income/get_income.php?id=<id>` — детальна інформація про один запис приходу (включно з обчисленим полем `received`: `0|1`).
- `POST api/income/set_incomes.php` — `action=add|edit|delete` для керування записами приходу з зовнішніх інтеграцій.
- `POST api/income/mark_received.php` — позначення отримання (`id`, опціонально `received=1|0`).
- `GET api/income/get_monthly_income.php?month=<1..12>&year=<YYYY>` — сума очікуваного/отриманого приходу за конкретний місяць, витрати за цей місяць та чистий баланс.
- `GET api/income/get_ical_feed.php` — підписка зовнішнього календаря на події приходу; також у `api/subscriptions/get_ical_feed.php` підтримується `include_income=1`.

---

## 5. Ключові CSS-класи стилізації приходу (`styles/styles.css`, `styles/dark-theme.css`)
- `.income-card` — кореневий модифікатор елемента `.subscription` на `income.php` (вертикальне вирівнювання `.name` разом із `.income-status-pill`).
- `.income-status-pill.received` / `.income-status-pill.pending` — компактні бейджі «Отримано» (зелений) та «Очікується» (бурштиновий) у списку й сітці.
- `.income-amount`, `.details-price.income-price`, `.subscription-item.income-item .subscription-item-price`, `.statistic .income-value` — зелений колір `var(--success-color)` сум приходу.
- `.balance-positive` / `.statistic .balance-positive` та `.balance-negative` / `.statistic .balance-negative` — зелена або червона індикація чистого балансу на `index.php`, `calendar.php` і `stats.php`.
- `.calendar .calendar-event.income-event` — зелена плашка надходження в сітці календаря.
