<?php

// Adds income tracking tables symmetrical to subscriptions, plus the opt-in
// user setting to derive monthly/period budgets directly from active income.

$db->exec("CREATE TABLE IF NOT EXISTS incomes (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    name TEXT NOT NULL,
    logo TEXT,
    logo_text_color TEXT DEFAULT NULL,
    logo_variant TEXT DEFAULT NULL,
    price REAL NOT NULL,
    currency_id INTEGER,
    next_payment DATE,
    cycle INTEGER,
    frequency INTEGER DEFAULT 1,
    notes TEXT,
    payment_method_id INTEGER,
    payer_user_id INTEGER,
    category_id INTEGER,
    folder_id INTEGER DEFAULT NULL,
    notify BOOLEAN DEFAULT false,
    notify_days_before INTEGER DEFAULT -1,
    inactive BOOLEAN DEFAULT false,
    url TEXT,
    user_id INTEGER,
    cancellation_date DATE DEFAULT NULL,
    replacement_income_id INTEGER DEFAULT NULL,
    auto_renew BOOLEAN DEFAULT true,
    start_date DATE DEFAULT NULL,
    paid_at TEXT DEFAULT NULL,
    FOREIGN KEY(currency_id) REFERENCES currencies(id),
    FOREIGN KEY(cycle) REFERENCES cycles(id),
    FOREIGN KEY(payment_method_id) REFERENCES payment_methods(id),
    FOREIGN KEY(payer_user_id) REFERENCES household(id),
    FOREIGN KEY(category_id) REFERENCES categories(id),
    FOREIGN KEY(folder_id) REFERENCES folders(id)
)");

$db->exec('CREATE INDEX IF NOT EXISTS idx_incomes_user_inactive_next_payment
           ON incomes (user_id, inactive, next_payment)');

$db->exec('CREATE INDEX IF NOT EXISTS idx_incomes_user_notify_inactive
           ON incomes (user_id, notify, inactive)');

$db->exec("CREATE TABLE IF NOT EXISTS income_payers (
    income_id INTEGER NOT NULL,
    payer_id INTEGER NOT NULL,
    PRIMARY KEY (income_id, payer_id),
    FOREIGN KEY (income_id) REFERENCES incomes(id) ON DELETE CASCADE,
    FOREIGN KEY (payer_id) REFERENCES household(id)
)");

$db->exec('CREATE INDEX IF NOT EXISTS idx_income_payers_payer
           ON income_payers (payer_id)');

$db->exec("CREATE TABLE IF NOT EXISTS income_categories (
    income_id INTEGER NOT NULL,
    category_id INTEGER NOT NULL,
    PRIMARY KEY (income_id, category_id),
    FOREIGN KEY (income_id) REFERENCES incomes(id) ON DELETE CASCADE,
    FOREIGN KEY (category_id) REFERENCES categories(id)
)");

$db->exec('CREATE INDEX IF NOT EXISTS idx_income_categories_category
           ON income_categories (category_id)');

$db->exec("CREATE TABLE IF NOT EXISTS total_yearly_income (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    user_id INTEGER NOT NULL,
    date DATE NOT NULL,
    cost REAL NOT NULL,
    currency INTEGER NOT NULL
)");

$db->exec('CREATE INDEX IF NOT EXISTS idx_total_yearly_income_user_date
           ON total_yearly_income (user_id, date)');

$column = $db->query("SELECT * FROM pragma_table_info('user') WHERE name='budget_from_income'");
if ($column && $column->fetchArray(SQLITE3_ASSOC) === false) {
    $db->exec("ALTER TABLE user ADD COLUMN budget_from_income INTEGER NOT NULL DEFAULT 0");
}

?>
