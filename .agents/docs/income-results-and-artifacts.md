# Результати реалізації та артефакти верифікації модуля «Прихід»

## 1. Підсумок перевірок
- **PHP автотести (`php tests/run.php`)**: **303 / 303 пройдено** (`4021` assertions, `0` помилок).
- **Node.js автотести (`node --test tests/*.test.js`)**: **38 / 38 пройдено** (`0` помилок).
- **Синтаксис і локалізація**: `php -l` по всьому репозиторію — `0` помилок; `node --check` по всіх JS-скриптах — `0` помилок; аудит ключів `uk.php` / `en.php` — `0` відсутніх перекладів.
- **Браузерна E2E та візуальна верифікація**: перевірено світлу та темну теми, українську локаль та валюту `UAH` (`₴`), списковий і плитковий вигляд, спливаюче вікно деталей із кнопками «Продовжити» й «Отримано», дашборд, календар, графіки статистики, автобюджет і експорт у JSON/CSV (`0` помилок у консолі та мережі).

---

## 2. Реєстр усіх створених та змінених файлів

### Створені файли (`25`)
- **Міграція БД**:
  - `migrations/000073.php`
- **Серверні модулі (`includes/`)**:
  - `includes/income_payers.php`
  - `includes/income_categories.php`
  - `includes/upcoming_incomes.php`
  - `includes/list_incomes.php`
- **Сторінка, іконка та клієнтський скрипт**:
  - `income.php`
  - `scripts/income.js`
  - `images/siteicons/svg/mobile-menu/income.php`
- **AJAX-ендпоінти (`endpoints/income/` та `endpoints/incomes/`)**:
  - `endpoints/income/add.php`
  - `endpoints/income/get.php`
  - `endpoints/income/delete.php`
  - `endpoints/income/clone.php`
  - `endpoints/income/renew.php`
  - `endpoints/income/mark_received.php`
  - `endpoints/income/unmark_received.php`
  - `endpoints/income/exportcalendar.php`
  - `endpoints/income/getcalendar.php`
  - `endpoints/incomes/get.php`
  - `endpoints/incomes/bulkedit.php`
  - `endpoints/incomes/export.php`
- **REST API (`api/income/`)**:
  - `api/income/get_incomes.php`
  - `api/income/get_income.php`
  - `api/income/set_incomes.php`
  - `api/income/mark_received.php`
  - `api/income/get_monthly_income.php`
  - `api/income/get_ical_feed.php`
- **Автотести**:
  - `tests/cases/income_feature_test.php`

### Змінені файли (`37`)
- **Цілісність довідників, логотипів та видалення акаунта**:
  - `endpoints/categories/category.php`
  - `endpoints/folders/folder.php`
  - `endpoints/household/household.php`
  - `endpoints/payments/delete.php`
  - `includes/logo_cleanup.php`
  - `endpoints/admin/deleteunusedlogos.php`
  - `endpoints/settings/deleteaccount.php`
  - `endpoints/admin/deleteuser.php`
- **Крон-задачі**:
  - `endpoints/cronjobs/updatenextpayment.php`
  - `endpoints/cronjobs/storetotalyearlycost.php`
  - `endpoints/cronjobs/sendnotifications.php`
- **Навігація, фільтри, попап деталей, PWA та стилі**:
  - `includes/header.php`
  - `includes/filters_menu.php`
  - `includes/sort_options.php`
  - `includes/subscription_details_popup.php`
  - `scripts/paid-actions.js`
  - `scripts/subscription-details.js`
  - `styles/styles.css`
  - `styles/dark-theme.css`
  - `manifest.php`
  - `service-worker.php`
- **Сторінки застосунку, розрахунки статистики, бюджет, експорт та API**:
  - `includes/stats_calculations.php`
  - `includes/stats_extra_calculations.php`
  - `index.php`
  - `calendar.php`
  - `stats.php`
  - `scripts/stats.js`
  - `settings.php`
  - `scripts/settings.js`
  - `endpoints/user/budget.php`
  - `profile.php`
  - `scripts/profile.js`
  - `api/users/set_budget.php`
  - `api/subscriptions/get_ical_feed.php`
- **Локалізація та тести**:
  - `includes/i18n/uk.php`, `includes/i18n/en.php`
  - `scripts/i18n/uk.js`, `scripts/i18n/en.js`, `scripts/i18n/getlang.js`
  - `tests/cases/pwa_manifest_test.php`
  - `tests/paid_actions.test.js`

---

## 3. Еталонні скріншоти у проєкті (`.agents/docs/screenshots/`)

- [`screenshots/income_list_dark.png`](screenshots/income_list_dark.png) — сторінка «Прихід» (список, темна тема, бейджі «Отримано» та «Очікується»).
- [`screenshots/income_grid_dark.png`](screenshots/income_grid_dark.png) — сторінка «Прихід» (сітка карток, темна тема).
- [`screenshots/income_details_popup.png`](screenshots/income_details_popup.png) — спливаюче вікно деталей ручного приходу з кнопками швидкого продовження та підтвердження отримання.
- [`screenshots/dashboard_dark.png`](screenshots/dashboard_dark.png) — головна панель (темна тема: бюджет періоду та блок «Ваш прихід та баланс»).
- [`screenshots/dashboard_light.png`](screenshots/dashboard_light.png) — головна панель (світла тема: адаптивне перенесення карток без обрізання).
- [`screenshots/calendar_dark.png`](screenshots/calendar_dark.png) — календар із подіями приходу (`+`) та витрат.
- [`screenshots/stats_dark.png`](screenshots/stats_dark.png) — статистика грошового потоку, зелений чистий баланс та 12-місячний графік «Прихід vs Витрати».
- [`screenshots/settings_budget_income.png`](screenshots/settings_budget_income.png) — налаштування автоматичного розрахунку бюджету від суми приходу.
- [`screenshots/profile_export_dark.png`](screenshots/profile_export_dark.png) — експорт приходу в JSON та CSV у профілі.
