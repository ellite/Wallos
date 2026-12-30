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

  Importing replaces everything listed above: the account ends up holding what
  the document holds, with the document's main currency and budgets. It is all or
  nothing. The first category ("No category") and the first household member keep
  their database rows, which parts of the application rely on, and take the
  names the document gives them.
*/

require_once __DIR__ . '/inputvalidation.php';
require_once __DIR__ . '/payment_schedule.php';
require_once __DIR__ . '/budget_period_calculations.php';
require_once __DIR__ . '/subscription_payers.php';
require_once __DIR__ . '/subscription_categories.php';
require_once __DIR__ . '/logo_cleanup.php';
require_once __DIR__ . '/notify_days.php';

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
        $row = notificationDaysPublic($row);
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
            'notify_days_list' => $row['notify_days_list'],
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
 * Replaces an account's data with the records of an export, all of it or none.
 *
 * @return array Counts of what was imported, of subscriptions removed, and notes.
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

    $userId = (int) $userId;
    $written = [];
    // Any failed statement must abort the import. Left on afterwards: switching
    // exceptions off again is deprecated from PHP 8.3.
    $db->enableExceptions(true);
    $db->exec('BEGIN IMMEDIATE');
    try {
        $files = wallos_import_user_files($db, $userId);
        $removed = (int) $db->querySingle('SELECT COUNT(*) FROM subscriptions WHERE user_id = ' . $userId);
        wallos_import_clear($db, $userId);
        // Associative decoding cannot distinguish a JSON array from an object
        // with consecutive numeric keys. Check the original JSON field type.
        foreach ((array) (json_decode($json)->subscriptions ?? []) as $index => $subscription) {
            if (is_object($subscription) && isset($subscription->notify_days_list)
                && !is_array($subscription->notify_days_list)) {
                throw new WallosImportException("subscriptions[$index].notify_days_list must be an array or null.");
            }
        }
        $summary = wallos_import_records($db, $userId, $data, $logoDir, $written);
        $db->exec('COMMIT');
    } catch (Throwable $error) {
        $db->exec('ROLLBACK');
        foreach ($written as $filename) {
            @unlink(rtrim($logoDir, '/') . '/' . $filename);
        }
        throw $error;
    }

    // Only once the replacement is certain.
    foreach ($files as $filename) {
        deleteLogoFileIfUnused($db, $filename, $logoDir);
    }

    return $summary + ['removed_subscriptions' => $removed];
}

/** The uploaded pictures an account's rows name. Bundled icons are paths and are left alone. */
function wallos_import_user_files($db, $userId)
{
    $names = [];
    foreach (wallos_data_rows($db, 'SELECT logo, logo_variant FROM subscriptions WHERE user_id = :userId', $userId) as $row) {
        array_push($names, $row['logo'], $row['logo_variant']);
    }
    foreach (wallos_data_rows($db, 'SELECT icon FROM payment_methods WHERE user_id = :userId', $userId) as $row) {
        $names[] = $row['icon'];
    }

    return array_values(array_unique(array_filter($names, fn($name) => (string) $name !== '' && strpos((string) $name, '/') === false)));
}

/** Removes what an import replaces, apart from the two rows it renames instead. */
function wallos_import_clear($db, $userId)
{
    $userId = (int) $userId;
    $mine = "SELECT id FROM subscriptions WHERE user_id = $userId";
    $db->exec("DELETE FROM subscription_payers WHERE subscription_id IN ($mine)");
    $db->exec("DELETE FROM subscription_categories WHERE subscription_id IN ($mine)");
    foreach (['subscriptions', 'folders', 'payment_methods', 'total_yearly_cost', 'currencies'] as $table) {
        $db->exec("DELETE FROM $table WHERE user_id = $userId");
    }
    foreach (['categories', 'household'] as $table) {
        $db->exec("DELETE FROM $table WHERE user_id = $userId AND id <> (SELECT MIN(id) FROM $table WHERE user_id = $userId)");
    }
}

function wallos_import_records($db, $userId, array $data, $logoDir, array &$written)
{
    $images = is_array($data['images'] ?? null) ? $data['images'] : [];
    $added = array_fill_keys(['currencies', 'categories', 'payment_methods', 'household', 'folders', 'subscriptions'], 0);
    $warnings = [];

    $currencyMap = [];
    foreach (wallos_import_list($data, 'currencies') as $index => $currency) {
        $where = "currencies[$index]";
        $rate = is_numeric($currency['rate'] ?? null) && $currency['rate'] > 0 ? (float) $currency['rate'] : null;
        $isMain = $currency['id'] === ($data['main_currency'] ?? null);
        if ($rate === null && !$isMain) {
            $warnings['rates'] = 'Some exchange rates need to be updated.';
        }
        $currencyMap[$currency['id']] = wallos_import_insert($db, 'currencies', [
            'name' => wallos_import_text($currency, 'name', $where),
            'symbol' => wallos_import_text($currency, 'symbol', $where),
            'code' => wallos_import_text($currency, 'code', $where),
            // Rates are relative to the main currency.
            'rate' => (string) ($isMain ? 1.0 : ($rate ?? 1.0)),
            'user_id' => $userId,
        ]);
        $added['currencies']++;
    }
    $main = $data['main_currency'] ?? null;
    if (!is_int($main) || !isset($currencyMap[$main])) {
        throw new WallosImportException('"main_currency" must be one of the currencies in the file.');
    }
    $db->exec('UPDATE user SET main_currency = ' . (int) $currencyMap[$main] . ' WHERE id = ' . (int) $userId);

    // The file's oldest category and household member take over the rows that
    // stayed; the rest are new.
    $keeping = function ($table, array $records, callable $values) use ($db, $userId, &$added) {
        $kept = $db->querySingle("SELECT MIN(id) FROM $table WHERE user_id = " . (int) $userId);
        $oldest = $records ? min(array_column($records, 'id')) : null;
        $map = [];
        foreach ($records as $index => $record) {
            $row = $values($record, $index);
            if ($record['id'] === $oldest && $kept !== null) {
                $set = implode(', ', array_map(fn($column) => "\"$column\" = :$column", array_keys($row)));
                $stmt = $db->prepare("UPDATE $table SET $set WHERE id = :id");
                foreach ($row as $column => $value) {
                    $stmt->bindValue(':' . $column, $value);
                }
                $stmt->bindValue(':id', $kept, SQLITE3_INTEGER);
                $stmt->execute();
                $map[$record['id']] = $kept;
            } else {
                $map[$record['id']] = wallos_import_insert($db, $table, $row + ['user_id' => $userId]);
            }
            $added[$table]++;
        }

        return $map;
    };

    $categoryMap = $keeping('categories', wallos_import_list($data, 'categories'), fn($category, $index) => [
        'name' => wallos_import_text($category, 'name', "categories[$index]"), 'order' => $index + 1,
    ]);
    $memberMap = $keeping('household', wallos_import_list($data, 'household'), fn($member, $index) => [
        'name' => wallos_import_text($member, 'name', "household[$index]"),
        'email' => wallos_import_text($member, 'email', "household[$index]", false),
    ]);

    $methodMap = [];
    foreach (wallos_import_list($data, 'payment_methods') as $index => $method) {
        // Only the bundled icons may be named by path.
        $icon = $method['icon'] ?? '';
        if (!is_string($icon) || !preg_match('#^images/uploads/icons/[A-Za-z0-9_-]+\.png$#D', $icon)) {
            $icon = wallos_import_image($method['image'] ?? null, $images, $logoDir, $written) ?? '';
        }
        $methodMap[$method['id']] = wallos_import_insert($db, 'payment_methods', [
            'name' => wallos_import_text($method, 'name', "payment_methods[$index]"), 'icon' => $icon,
            'enabled' => ($method['enabled'] ?? true) ? 1 : 0, 'order' => $index + 1, 'user_id' => $userId,
        ]);
        $added['payment_methods']++;
    }

    $folderMap = [];
    foreach (wallos_import_list($data, 'folders') as $index => $folder) {
        $color = $folder['color'] ?? '';
        $folderMap[$folder['id']] = wallos_import_insert($db, 'folders', [
            'name' => wallos_import_text($folder, 'name', "folders[$index]"),
            'color' => is_string($color) && preg_match('/^#[0-9a-fA-F]{6}$/D', $color) ? $color : '#657ff1',
            'order' => $index + 1, 'user_id' => $userId,
        ]);
        $added['folders']++;
    }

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

        $related = function ($field, array $map) use ($subscription, $where) {
            $ids = $subscription[$field] ?? [];
            if (!is_array($ids)) {
                throw new WallosImportException("$where.$field must be a list.");
            }

            return array_values(array_unique(array_map(fn($id) => wallos_import_reference($id, $map, "$where.$field") ?? 0, $ids)));
        };
        $categoryIds = withoutNoCategory($db, $userId, array_values(array_filter($related('category_ids', $categoryMap))));
        $payerIds = array_values(array_filter($related('payer_ids', $memberMap)));

        $notes = $subscription['notes'] ?? '';
        $url = $subscription['url'] ?? '';
        if (!is_string($notes) || strlen($notes) > 20000 || !is_string($url) || strlen($url) > 2000) {
            throw new WallosImportException("$where has notes or a URL that are too long or not text.");
        }
        $url = preg_match('/^\s*(javascript|data|vbscript|file):/i', $url) ? '' : htmlspecialchars(trim($url));

        $days = $subscription['notify_days_before'] ?? null;
        // Preserve legacy integer days; null follows the existing global fallback.
        if (!isset($subscription['notify_days_list']) && $days !== null && (!is_int($days) || $days < -1)) {
            throw new WallosImportException("$where.notify_days_before must be an integer >= -1 or null.");
        }
        $days = json_encode([$days ?? -1]);
        if (isset($subscription['notify_days_list'])) {
            if (!is_array($subscription['notify_days_list'])) {
                throw new WallosImportException("$where.notify_days_list must be an array or null.");
            }
            try {
                $days = notificationDaysStorage(['notify_days_list' => $subscription['notify_days_list']]);
            } catch (InvalidArgumentException $error) {
                throw new WallosImportException("$where.notify_days_list: " . $error->getMessage());
            }
        }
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
            'notify_days_before' => $days,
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

    // One recorded cost per day.
    $recorded = [];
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

    wallos_import_budget($db, $userId, $data['budget'] ?? null);

    return ['added' => $added, 'notes' => array_values($warnings)];
}

/** Sets the budgets to the document's, or to none where it has none. */
function wallos_import_budget($db, $userId, $budget)
{
    $budget = is_array($budget) ? $budget : [];
    $amount = fn($key) => is_int($budget[$key] ?? null) || is_float($budget[$key] ?? null) ? max(0, (float) $budget[$key]) : 0.0;

    $stmt = $db->prepare('UPDATE user SET budget = :monthly, period_budget = :period, budget_period_type = :type,
        budget_period_anchor_date = :anchor, budget_period_second_day = :second, use_custom_period = :custom WHERE id = :id');
    $stmt->bindValue(':custom', ($budget['use_custom_period'] ?? false) === true ? 1 : 0, SQLITE3_INTEGER);
    $stmt->bindValue(':monthly', round($amount('monthly'), 2), SQLITE3_FLOAT);
    $stmt->bindValue(':period', round($amount('period'), 2), SQLITE3_FLOAT);
    $stmt->bindValue(':type', sanitizeBudgetPeriodType($budget['period_type'] ?? 'monthly'), SQLITE3_TEXT);
    $stmt->bindValue(':anchor', sanitizeBudgetAnchorDate($budget['period_anchor_date'] ?? getDefaultBudgetAnchorDate()), SQLITE3_TEXT);
    $stmt->bindValue(':second', sanitizeBudgetSecondDay($budget['period_second_day'] ?? 16), SQLITE3_INTEGER);
    $stmt->bindValue(':id', $userId, SQLITE3_INTEGER);
    $stmt->execute();
}
