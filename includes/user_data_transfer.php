<?php
/*
  Export and import of one account's data, as a single JSON document.

  {
    "format": "wallos-user-data", "version": 1, "main_currency": <currency id>,
    "budget": {monthly, period, period_type, period_anchor_date, period_second_day, use_custom_period},
    "currencies":      [{id, name, symbol, code, rate}],
    "categories":      [{id, name}],
    "payment_methods": [{id, name, enabled, icon?, image?}],
    "household":       [{id, name, email}],
    "folders":         [{id, name, color}],
    "subscriptions":   [{id, name, price, currency_id, cycle, frequency, next_payment, ...,
                         category_ids: [], payer_ids: [], logo?, logo_variant?}],
    "cost_history":    [{date, cost (per year), currency_id}],
    "images":          {"<key>": "<base64>"}
  }

  The ids only link records inside the document; importing assigns new ones.
  Text is plain here and HTML-escaped in the database. Settings, notification
  credentials and API keys are deliberately left out.

  Importing only ever adds. Currencies, categories, payment methods, household
  members and folders are matched by code or name, and a subscription the
  account already has is skipped, so importing the same file twice is harmless.
  Budgets are taken only by an account that has none.
*/

require_once __DIR__ . '/inputvalidation.php';
require_once __DIR__ . '/payment_schedule.php';
require_once __DIR__ . '/budget_period_calculations.php';
require_once __DIR__ . '/subscription_payers.php';
require_once __DIR__ . '/subscription_categories.php';

const WALLOS_DATA_FORMAT = 'wallos-user-data';
const WALLOS_DATA_VERSION = 1;
const WALLOS_DATA_MAX_BYTES = 20 * 1024 * 1024;
const WALLOS_DATA_MAX_RECORDS = 5000;
const WALLOS_DATA_MAX_IMAGE_BYTES = 2 * 1024 * 1024;
const WALLOS_DATA_MAX_IMAGE_PIXELS = 4000000;

class WallosImportException extends RuntimeException
{
}

function wallos_data_rows($db, $sql, $userId)
{
    $stmt = $db->prepare($sql);
    $stmt->bindValue(':userId', $userId, SQLITE3_INTEGER);
    $result = $stmt->execute();
    $rows = [];
    while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
        $rows[] = $row;
    }

    return $rows;
}

function wallos_data_plain($value)
{
    return htmlspecialchars_decode((string) $value, ENT_QUOTES);
}

function wallos_data_date($value)
{
    return wallos_valid_payment_date($value) ? $value : null;
}

function wallos_export_user_data($db, $userId, $logoDir, $embedImages = true)
{
    $images = [];
    // Returns the key under which a stored logo file was added, or null.
    $addImage = function ($filename) use (&$images, $logoDir, $embedImages) {
        $filename = basename((string) $filename);
        $path = rtrim($logoDir, '/') . '/' . $filename;
        if ($filename === '' || !is_file($path) || filesize($path) > WALLOS_DATA_MAX_IMAGE_BYTES) {
            return null;
        }
        if ($embedImages) {
            $images[$filename] ??= base64_encode(file_get_contents($path));
        }

        return $filename;
    };

    $currencies = array_map(fn($row) => [
        'id' => $row['id'], 'name' => wallos_data_plain($row['name']), 'symbol' => wallos_data_plain($row['symbol']),
        'code' => wallos_data_plain($row['code']), 'rate' => (float) $row['rate'],
    ], wallos_data_rows($db, 'SELECT * FROM currencies WHERE user_id = :userId ORDER BY id', $userId));

    $categories = array_map(fn($row) => ['id' => $row['id'], 'name' => wallos_data_plain($row['name'])],
        wallos_data_rows($db, 'SELECT * FROM categories WHERE user_id = :userId ORDER BY "order", id', $userId));

    $paymentMethods = [];
    foreach (wallos_data_rows($db, 'SELECT * FROM payment_methods WHERE user_id = :userId ORDER BY "order", id', $userId) as $row) {
        $method = ['id' => $row['id'], 'name' => wallos_data_plain($row['name']), 'enabled' => (bool) $row['enabled']];
        if (strpos((string) $row['icon'], 'images/uploads/icons/') === 0) {
            $method['icon'] = $row['icon'];
        } else {
            $method['image'] = $addImage($row['icon']);
        }
        $paymentMethods[] = $method;
    }

    $household = array_map(fn($row) => [
        'id' => $row['id'], 'name' => wallos_data_plain($row['name']), 'email' => wallos_data_plain($row['email'] ?? ''),
    ], wallos_data_rows($db, 'SELECT * FROM household WHERE user_id = :userId ORDER BY id', $userId));

    $folders = array_map(fn($row) => [
        'id' => $row['id'], 'name' => wallos_data_plain($row['name']), 'color' => $row['color'],
    ], wallos_data_rows($db, 'SELECT * FROM folders WHERE user_id = :userId ORDER BY "order", id', $userId));

    $user = $db->querySingle('SELECT main_currency, budget, period_budget, budget_period_type, budget_period_anchor_date,
        budget_period_second_day, use_custom_period FROM user WHERE id = ' . (int) $userId, true);
    $mainCurrency = (int) $user['main_currency'];

    // Links to rows that no longer exist are dropped rather than exported.
    $known = fn($list) => array_flip(array_column($list, 'id'));
    $currencyIds = $known($currencies);
    $methodIds = $known($paymentMethods);
    $folderIds = $known($folders);
    $categoryIds = $known($categories);
    $memberIds = $known($household);

    $rows = wallos_data_rows($db, 'SELECT * FROM subscriptions WHERE user_id = :userId ORDER BY id', $userId);
    $payers = getPayersBySubscription($db, $rows);
    $links = getCategoriesBySubscription($db, $rows);
    $subscriptions = [];
    foreach ($rows as $row) {
        $cycle = (int) $row['cycle'];
        $subscriptions[] = [
            'id' => $row['id'],
            'name' => wallos_data_plain($row['name']),
            'price' => (float) $row['price'],
            'currency_id' => isset($currencyIds[$row['currency_id']]) ? $row['currency_id'] : $mainCurrency,
            'cycle' => $cycle,
            'frequency' => $cycle === 5 ? 1 : max(1, min(366, (int) $row['frequency'])),
            'next_payment' => $row['next_payment'],
            'anchor_date' => wallos_data_date($row['anchor_date']),
            'start_date' => wallos_data_date($row['start_date']),
            'cancellation_date' => wallos_data_date($row['cancellation_date']),
            'paid_at' => wallos_data_date($row['paid_at']),
            'auto_renew' => (bool) $row['auto_renew'],
            'inactive' => (bool) $row['inactive'],
            'notify' => (bool) $row['notify'],
            'notify_days_before' => $row['notify_days_before'],
            'notes' => (string) $row['notes'],
            'url' => wallos_data_plain($row['url']),
            'payment_method_id' => isset($methodIds[$row['payment_method_id']]) ? $row['payment_method_id'] : null,
            'folder_id' => isset($folderIds[$row['folder_id']]) ? $row['folder_id'] : null,
            'category_ids' => array_values(array_filter($links[$row['id']] ?? [], fn($id) => isset($categoryIds[$id]))),
            'payer_ids' => array_values(array_filter($payers[$row['id']] ?? [], fn($id) => isset($memberIds[$id]))),
            'replacement_subscription_id' => $row['replacement_subscription_id'] ?: null,
            'logo' => $addImage($row['logo']),
            'logo_variant' => $addImage($row['logo_variant']),
            'logo_text_color' => $row['logo_text_color'],
        ];
    }

    // The recorded costs behind the statistics trend.
    $costHistory = [];
    foreach (wallos_data_rows($db, 'SELECT date, cost, currency FROM total_yearly_cost WHERE user_id = :userId ORDER BY date, id', $userId) as $row) {
        if (wallos_valid_payment_date((string) $row['date']) && isset($currencyIds[(int) $row['currency']])) {
            $costHistory[] = ['date' => (string) $row['date'], 'cost' => (float) $row['cost'], 'currency_id' => (int) $row['currency']];
        }
    }

    return [
        'format' => WALLOS_DATA_FORMAT,
        'version' => WALLOS_DATA_VERSION,
        'main_currency' => $mainCurrency,
        'budget' => [
            'monthly' => (float) $user['budget'],
            'period' => (float) $user['period_budget'],
            'period_type' => $user['budget_period_type'],
            'period_anchor_date' => $user['budget_period_anchor_date'],
            'period_second_day' => $user['budget_period_second_day'],
            'use_custom_period' => !empty($user['use_custom_period']),
        ],
        'currencies' => $currencies,
        'categories' => $categories,
        'payment_methods' => $paymentMethods,
        'household' => $household,
        'folders' => $folders,
        'subscriptions' => $subscriptions,
        'cost_history' => $costHistory,
        'images' => (object) $images,
    ];
}

/** A list of records, each with a unique positive integer id. */
function wallos_import_list(array $data, $key)
{
    $list = $data[$key] ?? [];
    if (!is_array($list) || count($list) > WALLOS_DATA_MAX_RECORDS) {
        throw new WallosImportException("\"$key\" must be a list of at most " . WALLOS_DATA_MAX_RECORDS . ' records.');
    }
    $seen = [];
    foreach ($list as $index => $record) {
        $id = is_array($record) ? ($record['id'] ?? null) : null;
        if (!is_int($id) || $id < 1 || isset($seen[$id])) {
            throw new WallosImportException("{$key}[$index] needs a unique positive integer \"id\".");
        }
        $seen[$id] = true;
    }

    return array_values($list);
}

/** Text as the database stores it: trimmed and HTML-escaped. */
function wallos_import_text(array $record, $field, $where, $required = true)
{
    $value = $record[$field] ?? '';
    if (!is_string($value) || strlen($value) > 1000) {
        throw new WallosImportException("$where.$field must be text of at most 1000 bytes.");
    }
    $value = trim($value);
    if ($required && $value === '') {
        throw new WallosImportException("$where.$field is required.");
    }

    return htmlspecialchars($value);
}

function wallos_import_optional_date(array $record, $field, $where)
{
    $value = $record[$field] ?? null;
    if ($value === null || $value === '') {
        return null;
    }
    if (!wallos_valid_payment_date($value)) {
        throw new WallosImportException("$where.$field must be a date (YYYY-MM-DD).");
    }

    return $value;
}

/** Translates an id used in the file into the id it has in the database. */
function wallos_import_reference($value, array $map, $where)
{
    if ($value === null) {
        return null;
    }
    if (!is_int($value) || !isset($map[$value])) {
        throw new WallosImportException("$where refers to a record that is not in the file.");
    }

    return $map[$value];
}

/**
 * Re-encodes an embedded image as PNG under a new name, so nothing from the
 * file ends up on disk as it was sent.
 */
function wallos_import_image($key, array $images, $logoDir, array &$written)
{
    if (!is_string($key) || !isset($images[$key]) || !is_string($images[$key])) {
        return null;
    }
    if (isset($written[$key])) {
        return $written[$key];
    }

    $bytes = base64_decode($images[$key], true);
    $info = $bytes !== false && strlen($bytes) <= WALLOS_DATA_MAX_IMAGE_BYTES ? @getimagesizefromstring($bytes) : false;
    $allowed = [IMAGETYPE_PNG, IMAGETYPE_JPEG, IMAGETYPE_GIF, IMAGETYPE_WEBP];
    if (!$info || !in_array($info[2], $allowed, true) || $info[0] * $info[1] > WALLOS_DATA_MAX_IMAGE_PIXELS) {
        throw new WallosImportException('An embedded image is not a supported picture or is too large.');
    }
    $image = @imagecreatefromstring($bytes);
    if ($image === false) {
        throw new WallosImportException('An embedded image could not be read.');
    }
    imagepalettetotruecolor($image);
    imagealphablending($image, false);
    imagesavealpha($image, true);

    $filename = time() . '-import-' . bin2hex(random_bytes(8)) . '.png';
    if (!imagepng($image, rtrim($logoDir, '/') . '/' . $filename)) {
        throw new RuntimeException('Could not write a logo file.');
    }

    return $written[$key] = $filename;
}

function wallos_import_insert($db, $table, array $values)
{
    $columns = array_keys($values);
    $stmt = $db->prepare('INSERT INTO ' . $table . ' ("' . implode('", "', $columns) . '") VALUES (:'
        . implode(', :', $columns) . ')');
    foreach ($values as $column => $value) {
        $stmt->bindValue(':' . $column, $value);
    }
    $stmt->execute();

    return $db->lastInsertRowID();
}

function wallos_import_next_order($db, $table, $userId)
{
    return 1 + (int) $db->querySingle('SELECT MAX("order") FROM ' . $table . ' WHERE user_id = ' . (int) $userId);
}

/**
 * Adds the records of an export to an account, all of them or none.
 *
 * @return array Counts of what was added, and of subscriptions skipped.
 * @throws WallosImportException when the document is not acceptable.
 */
function wallos_import_user_data($db, $userId, $json, $logoDir)
{
    if (!is_string($json) || strlen($json) > WALLOS_DATA_MAX_BYTES) {
        throw new WallosImportException('The file is larger than 20 MB.');
    }
    $data = json_decode($json, true);
    if (!is_array($data) || ($data['format'] ?? null) !== WALLOS_DATA_FORMAT) {
        throw new WallosImportException('This is not a Wallos data export.');
    }
    if (($data['version'] ?? null) !== WALLOS_DATA_VERSION) {
        throw new WallosImportException('This export version is not supported by this server.');
    }

    $written = [];
    // Any failed statement must abort the import. Left on afterwards: switching
    // exceptions off again is deprecated from PHP 8.3.
    $db->enableExceptions(true);
    $db->exec('BEGIN IMMEDIATE');
    try {
        $summary = wallos_import_records($db, (int) $userId, $data, $logoDir, $written);
        $db->exec('COMMIT');

        return $summary;
    } catch (Throwable $error) {
        $db->exec('ROLLBACK');
        foreach ($written as $filename) {
            @unlink(rtrim($logoDir, '/') . '/' . $filename);
        }
        throw $error;
    }
}

function wallos_import_records($db, $userId, array $data, $logoDir, array &$written)
{
    $images = is_array($data['images'] ?? null) ? $data['images'] : [];
    $added = array_fill_keys(['currencies', 'categories', 'payment_methods', 'household', 'folders', 'subscriptions'], 0);
    $warnings = [];

    // Existing rows by lower-cased match key, so they are reused.
    $existing = function ($table, $column) use ($db, $userId) {
        $map = [];
        foreach (wallos_data_rows($db, "SELECT id, $column AS match_value FROM $table WHERE user_id = :userId ORDER BY id DESC", $userId) as $row) {
            $map[mb_strtolower(wallos_data_plain($row['match_value']))] = $row['id'];
        }

        return $map;
    };
    $matchKey = fn($escaped) => mb_strtolower(wallos_data_plain($escaped));

    // Currencies. Rates are relative to the account's main currency, so new
    // ones are rebased from the file's main currency onto this account's.
    $currencies = wallos_import_list($data, 'currencies');
    $mainCode = strtoupper(wallos_data_plain($db->querySingle(
        'SELECT c.code FROM currencies c JOIN user u ON u.main_currency = c.id WHERE u.id = ' . $userId)));
    $base = null;
    foreach ($currencies as $currency) {
        if (is_string($currency['code'] ?? null) && strtoupper(trim($currency['code'])) === $mainCode && (float) ($currency['rate'] ?? 0) > 0) {
            $base = (float) $currency['rate'];
        }
    }
    $known = $existing('currencies', 'code');
    $currencyMap = [];
    foreach ($currencies as $index => $currency) {
        $where = "currencies[$index]";
        $code = wallos_import_text($currency, 'code', $where);
        $key = $matchKey($code);
        if (!isset($known[$key])) {
            $rate = is_numeric($currency['rate'] ?? null) && $currency['rate'] > 0 ? (float) $currency['rate'] : 1.0;
            if ($base === null) {
                $warnings['rates'] = 'Exchange rates of new currencies need to be updated.';
            }
            $known[$key] = wallos_import_insert($db, 'currencies', [
                'name' => wallos_import_text($currency, 'name', $where),
                'symbol' => wallos_import_text($currency, 'symbol', $where),
                'code' => $code,
                'rate' => (string) ($base === null ? $rate : $rate / $base),
                'user_id' => $userId,
            ]);
            $added['currencies']++;
        }
        $currencyMap[$currency['id']] = $known[$key];
    }

    $known = $existing('categories', 'name');
    $categoryMap = [];
    foreach (wallos_import_list($data, 'categories') as $index => $category) {
        $name = wallos_import_text($category, 'name', "categories[$index]");
        $key = $matchKey($name);
        if (!isset($known[$key])) {
            $known[$key] = wallos_import_insert($db, 'categories', [
                'name' => $name, 'order' => wallos_import_next_order($db, 'categories', $userId), 'user_id' => $userId,
            ]);
            $added['categories']++;
        }
        $categoryMap[$category['id']] = $known[$key];
    }

    $known = $existing('payment_methods', 'name');
    $methodMap = [];
    foreach (wallos_import_list($data, 'payment_methods') as $index => $method) {
        $name = wallos_import_text($method, 'name', "payment_methods[$index]");
        $key = $matchKey($name);
        if (!isset($known[$key])) {
            // Only the bundled icons may be named by path.
            $icon = $method['icon'] ?? '';
            if (!is_string($icon) || !preg_match('#^images/uploads/icons/[A-Za-z0-9_-]+\.png$#D', $icon)) {
                $icon = wallos_import_image($method['image'] ?? null, $images, $logoDir, $written) ?? '';
            }
            $known[$key] = wallos_import_insert($db, 'payment_methods', [
                'name' => $name, 'icon' => $icon, 'enabled' => ($method['enabled'] ?? true) ? 1 : 0,
                'order' => wallos_import_next_order($db, 'payment_methods', $userId), 'user_id' => $userId,
            ]);
            $added['payment_methods']++;
        }
        $methodMap[$method['id']] = $known[$key];
    }

    $known = $existing('household', 'name');
    $memberMap = [];
    foreach (wallos_import_list($data, 'household') as $index => $member) {
        $name = wallos_import_text($member, 'name', "household[$index]");
        $key = $matchKey($name);
        if (!isset($known[$key])) {
            $known[$key] = wallos_import_insert($db, 'household', [
                'name' => $name, 'email' => wallos_import_text($member, 'email', "household[$index]", false), 'user_id' => $userId,
            ]);
            $added['household']++;
        }
        $memberMap[$member['id']] = $known[$key];
    }

    $known = $existing('folders', 'name');
    $folderMap = [];
    foreach (wallos_import_list($data, 'folders') as $index => $folder) {
        $name = wallos_import_text($folder, 'name', "folders[$index]");
        $key = $matchKey($name);
        if (!isset($known[$key])) {
            $color = $folder['color'] ?? '';
            $known[$key] = wallos_import_insert($db, 'folders', [
                'name' => $name,
                'color' => is_string($color) && preg_match('/^#[0-9a-fA-F]{6}$/D', $color) ? $color : '#657ff1',
                'order' => wallos_import_next_order($db, 'folders', $userId), 'user_id' => $userId,
            ]);
            $added['folders']++;
        }
        $folderMap[$folder['id']] = $known[$key];
    }

    // What makes two subscriptions "the same one". Each existing row can
    // absorb one imported record, so genuine twins in a file both survive.
    $signature = fn($name, $price, $currencyId, $cycle, $frequency, $next) => implode("\x1f",
        [$name, number_format((float) $price, 2, '.', ''), (int) $currencyId, (int) $cycle, (int) $frequency, $next]);
    $present = [];
    foreach (wallos_data_rows($db, 'SELECT * FROM subscriptions WHERE user_id = :userId', $userId) as $row) {
        $present[$signature(wallos_data_plain($row['name']), $row['price'], $row['currency_id'], $row['cycle'], $row['frequency'], $row['next_payment'])][] = $row['id'];
    }

    $skipped = 0;
    $subscriptionMap = [];
    $replacements = [];
    foreach (wallos_import_list($data, 'subscriptions') as $index => $subscription) {
        $where = "subscriptions[$index]";
        $name = wallos_import_text($subscription, 'name', $where);
        $price = $subscription['price'] ?? null;
        if (!(is_int($price) || is_float($price)) || !is_finite((float) $price)) {
            throw new WallosImportException("$where.price must be a number.");
        }
        $cycle = $subscription['cycle'] ?? null;
        if (!is_int($cycle) || !validate_frequency($cycle, 1, 5)) {
            throw new WallosImportException("$where.cycle must be 1 to 5.");
        }
        $frequency = $cycle === 5 ? 1 : ($subscription['frequency'] ?? null);
        if (!is_int($frequency) || !validate_frequency($frequency)) {
            throw new WallosImportException("$where.frequency must be 1 to 366.");
        }
        $next = $subscription['next_payment'] ?? null;
        if (!wallos_valid_payment_date($next)) {
            throw new WallosImportException("$where.next_payment must be a date (YYYY-MM-DD).");
        }
        $currencyId = wallos_import_reference($subscription['currency_id'] ?? null, $currencyMap, "$where.currency_id");
        if ($currencyId === null) {
            throw new WallosImportException("$where.currency_id is required.");
        }

        $key = $signature(wallos_data_plain($name), $price, $currencyId, $cycle, $frequency, $next);
        if (!empty($present[$key])) {
            $subscriptionMap[$subscription['id']] = array_shift($present[$key]);
            $skipped++;
            continue;
        }

        $related = function ($field, array $map) use ($subscription, $where) {
            $ids = $subscription[$field] ?? [];
            if (!is_array($ids)) {
                throw new WallosImportException("$where.$field must be a list.");
            }

            return array_values(array_unique(array_map(fn($id) => wallos_import_reference($id, $map, "$where.$field") ?? 0, $ids)));
        };
        $categoryIds = array_values(array_filter($related('category_ids', $categoryMap)));
        $payerIds = array_values(array_filter($related('payer_ids', $memberMap)));

        $notes = $subscription['notes'] ?? '';
        $url = $subscription['url'] ?? '';
        if (!is_string($notes) || strlen($notes) > 20000 || !is_string($url) || strlen($url) > 2000) {
            throw new WallosImportException("$where has notes or a URL that are too long or not text.");
        }
        $url = preg_match('/^\s*(javascript|data|vbscript|file):/i', $url) ? '' : htmlspecialchars(trim($url));

        $days = $subscription['notify_days_before'] ?? null;
        $textColor = $subscription['logo_text_color'] ?? null;
        $startDate = wallos_import_optional_date($subscription, 'start_date', $where);

        $newId = wallos_import_insert($db, 'subscriptions', [
            'name' => $name,
            'price' => (float) $price,
            'currency_id' => $currencyId,
            'cycle' => $cycle,
            'frequency' => $frequency,
            'next_payment' => $next,
            'anchor_date' => wallos_import_optional_date($subscription, 'anchor_date', $where)
                ?? wallos_anchor_date($startDate, $next, $cycle, $frequency),
            'start_date' => $startDate,
            'cancellation_date' => wallos_import_optional_date($subscription, 'cancellation_date', $where),
            'paid_at' => wallos_import_optional_date($subscription, 'paid_at', $where),
            'auto_renew' => $cycle !== 5 && ($subscription['auto_renew'] ?? true) ? 1 : 0,
            'inactive' => !empty($subscription['inactive']) ? 1 : 0,
            'notify' => !empty($subscription['notify']) ? 1 : 0,
            'notify_days_before' => is_int($days) ? max(-1, min(365, $days)) : null,
            'notes' => trim($notes),
            'url' => $url,
            'payment_method_id' => wallos_import_reference($subscription['payment_method_id'] ?? null, $methodMap, "$where.payment_method_id"),
            'folder_id' => wallos_import_reference($subscription['folder_id'] ?? null, $folderMap, "$where.folder_id"),
            'category_id' => $categoryIds[0] ?? null,
            'payer_user_id' => $payerIds[0] ?? null,
            'logo' => wallos_import_image($subscription['logo'] ?? null, $images, $logoDir, $written) ?? '',
            'logo_variant' => wallos_import_image($subscription['logo_variant'] ?? null, $images, $logoDir, $written),
            'logo_text_color' => in_array($textColor, ['dark', 'light'], true) ? $textColor : null,
            'user_id' => $userId,
        ]);
        saveSubscriptionPayers($db, $newId, $payerIds);
        saveSubscriptionCategories($db, $newId, $categoryIds);
        $subscriptionMap[$subscription['id']] = $newId;
        if (isset($subscription['replacement_subscription_id'])) {
            $replacements[$newId] = $subscription['replacement_subscription_id'];
        }
        $added['subscriptions']++;
    }

    // Linked last, once every subscription in the file has its new id.
    $stmt = $db->prepare('UPDATE subscriptions SET replacement_subscription_id = :replacement WHERE id = :id');
    foreach ($replacements as $id => $old) {
        if (is_int($old) && isset($subscriptionMap[$old]) && $subscriptionMap[$old] !== $id) {
            $stmt->bindValue(':replacement', $subscriptionMap[$old], SQLITE3_INTEGER);
            $stmt->bindValue(':id', $id, SQLITE3_INTEGER);
            $stmt->execute();
            $stmt->reset();
        }
    }

    // Recorded costs fill in days the account has nothing for.
    $recorded = array_flip(array_column(wallos_data_rows($db, 'SELECT date FROM total_yearly_cost WHERE user_id = :userId', $userId), 'date'));
    $history = $data['cost_history'] ?? [];
    if (!is_array($history) || count($history) > WALLOS_DATA_MAX_RECORDS) {
        throw new WallosImportException('"cost_history" must be a list of at most ' . WALLOS_DATA_MAX_RECORDS . ' records.');
    }
    foreach ($history as $index => $entry) {
        $date = is_array($entry) ? ($entry['date'] ?? null) : null;
        $cost = is_array($entry) ? ($entry['cost'] ?? null) : null;
        if (!wallos_valid_payment_date($date) || !(is_int($cost) || is_float($cost)) || !is_finite((float) $cost)) {
            throw new WallosImportException("cost_history[$index] needs a date and a cost.");
        }
        $currencyId = wallos_import_reference($entry['currency_id'] ?? null, $currencyMap, "cost_history[$index].currency_id");
        if ($currencyId !== null && !isset($recorded[$date])) {
            wallos_import_insert($db, 'total_yearly_cost', [
                'user_id' => $userId, 'date' => $date, 'cost' => (float) $cost, 'currency' => $currencyId,
            ]);
            $recorded[$date] = true;
        }
    }

    // $base converts amounts in the file's main currency into the account's.
    $budget = wallos_import_budget($db, $userId, $data['budget'] ?? null, $base, $warnings);

    return ['added' => $added, 'skipped_subscriptions' => $skipped, 'budget_imported' => $budget,
        'notes' => array_values($warnings)];
}

/** Sets the budgets of an account that has none. Returns whether it did. */
function wallos_import_budget($db, $userId, $budget, $base, array &$warnings)
{
    if (!is_array($budget)) {
        return false;
    }
    $amount = fn($key) => is_int($budget[$key] ?? null) || is_float($budget[$key] ?? null) ? max(0, (float) $budget[$key]) : 0.0;
    $monthly = $amount('monthly');
    $period = $amount('period');
    if ($monthly <= 0 && $period <= 0) {
        return false;
    }

    $current = $db->querySingle('SELECT budget, period_budget FROM user WHERE id = ' . (int) $userId, true);
    if ((float) $current['budget'] > 0 || (float) $current['period_budget'] > 0) {
        $warnings['budget'] = 'The account already has a budget, so it was kept.';

        return false;
    }
    if ($base === null) {
        $warnings['budget'] = 'The budget was not imported: it is in a currency that cannot be converted.';

        return false;
    }

    // An amount in the file's main currency, divided by that currency's rate
    // against the account's, which is 1 / $base.
    $stmt = $db->prepare('UPDATE user SET budget = :monthly, period_budget = :period, budget_period_type = :type,
        budget_period_anchor_date = :anchor, budget_period_second_day = :second, use_custom_period = :custom WHERE id = :id');
    $stmt->bindValue(':custom', ($budget['use_custom_period'] ?? false) === true ? 1 : 0, SQLITE3_INTEGER);
    $stmt->bindValue(':monthly', round($monthly * $base, 2), SQLITE3_FLOAT);
    $stmt->bindValue(':period', round($period * $base, 2), SQLITE3_FLOAT);
    $stmt->bindValue(':type', sanitizeBudgetPeriodType($budget['period_type'] ?? 'monthly'), SQLITE3_TEXT);
    $stmt->bindValue(':anchor', sanitizeBudgetAnchorDate($budget['period_anchor_date'] ?? getDefaultBudgetAnchorDate()), SQLITE3_TEXT);
    $stmt->bindValue(':second', sanitizeBudgetSecondDay($budget['period_second_day'] ?? 16), SQLITE3_INTEGER);
    $stmt->bindValue(':id', $userId, SQLITE3_INTEGER);
    $stmt->execute();

    return true;
}
