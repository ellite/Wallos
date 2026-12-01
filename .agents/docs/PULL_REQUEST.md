# feat: Add Income and Net Balance tracking (Прихід)

Hi @ellite! 👋

First of all, thank you for building and maintaining **Wallos** — it's an incredible tool and our favorite self-hosted subscription tracker.

We've been using Wallos to track subscriptions, but often felt the need to see recurring and one-time **income** alongside expenses to understand our **Net Monthly Cashflow (`Income − Expenses`)** and calculate budgets directly from real income streams, without having to use a completely separate, heavy accounting app.

We built this feature with **strict isolation and 100% backward compatibility** in mind. If you feel this fits into the vision of Wallos, we would love to contribute it! If you prefer keeping Wallos strictly focused only on subscriptions or want anything changed/restructured, we completely understand and are very happy to adapt to your feedback.

---

### Key Architectural Highlights (Zero Breaking Changes)

1. **Independent Database Tables (`migrations/000073.php`)**:
   - Incomes are stored in separate tables: `incomes`, `income_payers`, `income_categories`, and `total_yearly_income`.
   - Existing `subscriptions*` tables and queries are **100% untouched**.
   - No existing subscription queries, statistics, cancellation notifications, or AI recommendation logic are broken.
   - User account deletion and entity integrity checks (categories, folders, household members, payment methods, logos) cleanly clean up both `subscriptions` and `incomes`.

2. **1:1 Domain Symmetry with Subscriptions**:
   - Dedicated **Income** page (`income.php`) in top menu and mobile navigation right next to Subscriptions.
   - Same rich UX: List view, Grid view (with 3D flip card actions), search, multi-filters, sorting, folders, bulk actions, and logo search/upload.

3. **Confirmation Mechanics for Both Recurring & One-Time Income**:
   - **Recurring income (`cycle` 1–4)**:
     - `auto_renew = 1`: advances automatically on due date via `updatenextpayment.php` cron.
     - `auto_renew = 0`: manual confirmation mode; overdue items appear on Dashboard under *"Awaiting Confirmation"* with instant **"Mark as received"** and **"Renew"** actions.
   - **One-time income (`cycle = 5`)**:
     - `auto_renew = 1`: automatically becomes "Received" on the due date.
     - `auto_renew = 0`: shows clean amber *"Expected"* badge until manually confirmed, updating to green *"Received"*.

4. **Dashboard, Calendar & Cashflow Statistics**:
   - **Dashboard**: shows overdue incomes, upcoming incomes, and a dedicated **"Your Income & Balance"** section with **Net Monthly Balance** (`Income − Expenses`).
   - **Budgeting**: optional toggle in Settings to calculate monthly and period budget automatically from active income (`user.budget_from_income`).
   - **Calendar**: green income chips (`+...`) displayed alongside blue expense chips with monthly summary cards and iCal feed support.
   - **Statistics**: **"Income & Cashflow"** overview cards, a 12-month **"Income vs Expenses"** ApexCharts bar chart, and an **"Income by Category"** donut chart.
   - **Export & REST API**: JSON/CSV export in `profile.php` and full `/api/income/*` REST endpoints (`get_incomes`, `get_income`, `set_incomes`, `mark_received`, `get_monthly_income`, `get_ical_feed`).

5. **Translations**:
   - Full English (`en.php` / `en.js`) and Ukrainian (`uk.php` / `uk.js`) translations included, with zero missing i18n keys.

---

### Testing & Verification

- **PHP Test Suite (`php tests/run.php`)**: **303 / 303 tests pass** (4,021 assertions, 0 failures), including the complete suite of existing tests and new cases in `tests/cases/income_feature_test.php`.
- **Node.js Test Suite (`node --test tests/*.test.js`)**: **38 / 38 tests pass** (0 failures).
- **Linters**: `php -l` and `node --check` pass on all files with 0 syntax errors.
- **E2E Browser Verification**: Tested thoroughly in both **Light** and **Dark** themes across Desktop and Mobile viewports with zero console errors or failed network requests.

---

### Screenshots

| View | Dark Theme | Light Theme |
|---|---|---|
| **Income Page (List View)** | ![Income List Dark](https://raw.githubusercontent.com/Nathair/Wallos/feature/income-tracking/.agents/docs/screenshots/income_list_dark.png) | ![Income List Light](https://raw.githubusercontent.com/Nathair/Wallos/feature/income-tracking/.agents/docs/screenshots/dashboard_light.png) |
| **Income Page (Grid View)** | ![Income Grid Dark](https://raw.githubusercontent.com/Nathair/Wallos/feature/income-tracking/.agents/docs/screenshots/income_grid_dark.png) | |
| **Details Popup with Quick Actions** | ![Details Popup](https://raw.githubusercontent.com/Nathair/Wallos/feature/income-tracking/.agents/docs/screenshots/income_details_popup.png) | |
| **Dashboard (Net Balance & Budget)** | ![Dashboard Dark](https://raw.githubusercontent.com/Nathair/Wallos/feature/income-tracking/.agents/docs/screenshots/dashboard_dark.png) | ![Dashboard Light](https://raw.githubusercontent.com/Nathair/Wallos/feature/income-tracking/.agents/docs/screenshots/dashboard_light.png) |
| **Calendar (Income & Expenses)** | ![Calendar Dark](https://raw.githubusercontent.com/Nathair/Wallos/feature/income-tracking/.agents/docs/screenshots/calendar_dark.png) | |
| **Statistics (Cashflow Chart)** | ![Stats Dark](https://raw.githubusercontent.com/Nathair/Wallos/feature/income-tracking/.agents/docs/screenshots/stats_dark.png) | |

---

Please let us know what you think, and thank you again for all your hard work on Wallos!
