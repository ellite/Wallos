<?php
require_once '../../includes/connect_endpoint.php';

header('Content-Type: application/json; charset=utf-8');

if (!isset($_SESSION['loggedin']) || $_SESSION['loggedin'] !== true) {
    http_response_code(401);
    echo json_encode(['success' => false, 'message' => html_entity_decode(translate('session_expired', $i18n), ENT_QUOTES | ENT_HTML5, 'UTF-8')], JSON_INVALID_UTF8_SUBSTITUTE);
    $db->close();
    exit;
}

require_once '../../includes/currency_formatter.php';
require_once '../../includes/getdbkeys.php';
require_once '../../includes/logo_theme_variant.php';

include_once '../../includes/list_incomes.php';
require_once '../../includes/income_payers.php';
require_once '../../includes/income_categories.php';
require_once '../../includes/getsettings.php';

$formatter = new IntlDateFormatter(
    'en',
    IntlDateFormatter::SHORT,
    IntlDateFormatter::NONE,
    null,
    null,
    'MMM d, yyyy'
);

$sort = "next_payment";
$sortOrder = $sort;
$order = "ASC";

$params = [];
$sql = "SELECT * FROM incomes WHERE user_id = :userId";

if (isset($_GET['categories']) && $_GET['categories'] != "") {
    $allCategories = explode(',', $_GET['categories']);
    $sql .= " AND " . incomeCategoryFilterCondition($allCategories, $params);
}

if (isset($_GET['folders']) && $_GET['folders'] != "") {
    $allFolders = explode(',', $_GET['folders']);
    $placeholders = array_map(fn($idx) => ":folders{$idx}", array_keys($allFolders));
    $sql .= " AND (" . implode(' OR ', array_map(fn($placeholder) => "folder_id = {$placeholder}", $placeholders)) . ")";
    foreach ($allFolders as $idx => $folder) {
        $params[":folders{$idx}"] = $folder;
    }
}

if (isset($_GET['payments']) && $_GET['payments'] !== "") {
    $allPayments = explode(',', $_GET['payments']);
    $placeholders = array_map(fn($idx) => ":payments{$idx}", array_keys($allPayments));
    $sql .= " AND (" . implode(' OR ', array_map(fn($placeholder) => "payment_method_id = {$placeholder}", $placeholders)) . ")";
    foreach ($allPayments as $idx => $payment) {
        $params[":payments{$idx}"] = $payment;
    }
}

if (isset($_GET['members']) && $_GET['members'] != "") {
    $allMembers = explode(',', $_GET['members']);
    $sql .= " AND " . incomePayerFilterCondition($allMembers, $params);
}

if (isset($_GET['state']) && $_GET['state'] != "") {
    $sql .= " AND inactive = :inactive";
    $params[':inactive'] = $_GET['state'];
}

if (isset($_GET['renewalType']) && $_GET['renewalType'] != "") {
    if ($_GET['renewalType'] === 'onetime') {
        $sql .= " AND cycle = 5";
    } else {
        $sql .= " AND auto_renew = :auto_renew AND cycle != 5";
        $params[':auto_renew'] = $_GET['renewalType'];
    }
}

if (isset($_GET['notifications']) && $_GET['notifications'] !== "") {
    $notifTypes = array_filter(explode(',', $_GET['notifications']), fn($t) => in_array($t, ['reminder', 'cancellation', 'none']));
    $notifConditions = [];
    foreach ($notifTypes as $type) {
        if ($type === 'reminder') {
            $notifConditions[] = "notify = 1";
        } elseif ($type === 'cancellation') {
            $notifConditions[] = "(cancellation_date IS NOT NULL AND cancellation_date != '' AND cycle != 5)";
        } elseif ($type === 'none') {
            $notifConditions[] = "(notify = 0 AND (cancellation_date IS NULL OR cancellation_date = '' OR cycle = 5))";
        }
    }
    if (!empty($notifConditions)) {
        $sql .= " AND (" . implode(' OR ', $notifConditions) . ")";
    }
}

if (isset($_COOKIE['incomeSortOrder']) && $_COOKIE['incomeSortOrder'] != "") {
    $sort = $_COOKIE['incomeSortOrder'];
} elseif (isset($_COOKIE['sortOrder']) && $_COOKIE['sortOrder'] != "") {
    $sort = $_COOKIE['sortOrder'];
}

$sortOrder = $sort;
$allowedSortCriteria = ['name', 'id', 'next_payment', 'price', 'payer_user_id', 'category_id', 'payment_method_id', 'inactive', 'alphanumeric', 'renewal_type'];
$order = ($sort == "price" || $sort == "id") ? "DESC" : "ASC";

if ($sort == "alphanumeric") {
    $sort = "name";
}

if (!in_array($sort, $allowedSortCriteria)) {
    $sort = "next_payment";
}

if ($sort == "renewal_type") {
    $sort = "auto_renew";
}

$orderByClauses = [];

if ($settings['disabledToBottom'] === 'true') {
    if (in_array($sort, ["payer_user_id", "category_id", "payment_method_id"])) {
        $orderByClauses[] = "$sort $order";
        $orderByClauses[] = "inactive ASC";
    } else {
        $orderByClauses[] = "inactive ASC";
        $orderByClauses[] = "$sort $order";
    }
} else {
    $orderByClauses[] = "$sort $order";
    if ($sort != "inactive") {
        $orderByClauses[] = "inactive ASC";
    }
}

if ($sort != "next_payment") {
    $orderByClauses[] = "next_payment ASC";
}

$sql .= " ORDER BY " . implode(", ", $orderByClauses);

$stmt = $db->prepare($sql);
$stmt->bindValue(':userId', $userId, SQLITE3_INTEGER);

foreach ($params as $key => $value) {
    $stmt->bindValue($key, $value);
}

$result = $stmt->execute();
$incomes = [];
if ($result) {
    while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
        $incomes[] = $row;
    }
}

$payersByIncome = getPayersByIncome($db, $incomes);
$categoriesByIncome = getCategoriesByIncome($db, $incomes);
$paidStatusFilter = isset($_GET['paidStatus']) && in_array($_GET['paidStatus'], ['paid', 'unpaid']) ? $_GET['paidStatus'] : '';

$print = [];
foreach ($incomes as $income) {
    if ($income['inactive'] == 1 && isset($settings['hideDisabledSubscriptions']) && $settings['hideDisabledSubscriptions'] === 'true') {
        continue;
    }
    $cycle = $income['cycle'];
    $frequency = $income['frequency'];
    $receivedThisCycle = isIncomeReceived($income['paid_at'] ?? null, $cycle, $frequency, $income['next_payment'], $income['auto_renew'] ?? 1);
    if ($paidStatusFilter === 'paid' && !$receivedThisCycle) {
        continue;
    }
    if ($paidStatusFilter === 'unpaid' && $receivedThisCycle) {
        continue;
    }
    $id = $income['id'];
    $print[$id]['id'] = $id;
    $print[$id]['logo'] = $income['logo'] != "" ? "images/uploads/logos/" . $income['logo'] : "";
    $print[$id]['logo_text_color'] = $income['logo_text_color'] ?? null;
    $print[$id]['logo_variant'] = !empty($income['logo_variant']) ? "images/uploads/logos/" . $income['logo_variant'] : null;
    $print[$id]['name'] = $income['name'] ?? "";
    $print[$id]['billing_cycle'] = getBillingCycle($cycle, $frequency, $i18n);
    $print[$id]['one_time'] = ($cycle == 5);
    $paymentMethodId = $income['payment_method_id'];
    $print[$id]['currency_code'] = $currencies[$income['currency_id']]['code'];
    $currencyId = $income['currency_id'];
    $next_payment_timestamp = strtotime($income['next_payment']);
    $print[$id]['next_payment'] = $formatter->format($next_payment_timestamp);
    $print[$id]['auto_renew'] = $income['auto_renew'];
    $paymentIcon = $payment_methods[$paymentMethodId ?? ""]['icon'] ?? "";
    $paymentIconFolder = (strpos($paymentIcon, 'images/uploads/icons/') !== false) ? "" : "images/uploads/logos/";
    $print[$id]['payment_method_icon'] = $paymentIcon === "" ? "" : $paymentIconFolder . $paymentIcon;
    $print[$id]['payment_method_name'] = $payment_methods[$paymentMethodId ?? ""]['name'] ?? "";
    $print[$id]['payment_method_id'] = $paymentMethodId;
    $print[$id]['category_id'] = $income['category_id'];
    $print[$id]['category_ids'] = $categoriesByIncome[$id] ?? [];
    $print[$id]['folder_id'] = $income['folder_id'] ?? null;
    $print[$id]['payer_user_id'] = $income['payer_user_id'];
    $print[$id]['payer_user_ids'] = $payersByIncome[$id] ?? [];
    $print[$id]['price'] = floatval($income['price']);
    $print[$id]['sort_price'] = getSortPrice($income['price'], $income['currency_id'], $mainCurrencyId, $cycle, $frequency, $settings, $db);
    $print[$id]['progress'] = getSubscriptionProgress($cycle, $frequency, $income['next_payment']);
    $print[$id]['inactive'] = $income['inactive'];
    $print[$id]['received_this_cycle'] = $receivedThisCycle;
    $print[$id]['url'] = $income['url'] ?? "";
    $print[$id]['notes'] = $income['notes'] ?? "";
    $print[$id]['replacement_income_id'] = $income['replacement_income_id'];

    if (isset($settings['convertCurrency']) && $settings['convertCurrency'] === 'true' && $currencyId != $mainCurrencyId) {
        $print[$id]['price'] = getPriceConverted($print[$id]['price'], $currencyId, $db);
        $print[$id]['currency_code'] = $currencies[$mainCurrencyId]['code'];
    }
    if (isset($settings['showMonthlyPrice']) && $settings['showMonthlyPrice'] === 'true' && $cycle != 5) {
        $print[$id]['price'] = getPricePerMonth($cycle, $frequency, $print[$id]['price']);
    }
    if (isset($settings['showOriginalPrice']) && $settings['showOriginalPrice'] === 'true') {
        $print[$id]['original_price'] = floatval($income['price']);
        $print[$id]['original_currency_code'] = $currencies[$income['currency_id']]['code'];
    }
}

if ($sortOrder == "alphanumeric") {
    usort($print, function ($a, $b) {
        return strnatcmp(strtolower($a['name']), strtolower($b['name']));
    });
    if ($settings['disabledToBottom'] === 'true') {
        usort($print, function ($a, $b) {
            return $a['inactive'] - $b['inactive'];
        });
    }
}

if ($sortOrder == "category_id") {
    usort($print, function ($a, $b) use ($categories) {
        return ($categories[$a['category_id'] ?? ""]['order'] ?? PHP_INT_MAX) <=> ($categories[$b['category_id'] ?? ""]['order'] ?? PHP_INT_MAX);
    });
}

if ($sortOrder == "payment_method_id") {
    usort($print, function ($a, $b) use ($payment_methods) {
        return ($payment_methods[$a['payment_method_id'] ?? ""]['order'] ?? PHP_INT_MAX) <=> ($payment_methods[$b['payment_method_id'] ?? ""]['order'] ?? PHP_INT_MAX);
    });
}

$iconDir = '../../images/siteicons/svg/';
$readIcon = fn($name) => trim(file_get_contents($iconDir . $name . '.php'));
$mobileNavigation = $settings['mobileNavigation'] === 'true';

$icons = [
    'logo' => $readIcon('logo'),
    'automatic' => $readIcon('automatic'),
    'manual' => $readIcon('manual'),
];
if ($mobileNavigation) {
    foreach (['clone', 'delete', 'renew', 'edit', 'paid'] as $name) {
        $icons[$name] = $readIcon('mobile-menu/' . $name);
    }
}

$labels = [];
foreach (['payout_method', 'edit_income', 'edit', 'delete', 'clone', 'renew', 'cancel', 'mark_as_received', 'mark_as_unreceived', 'received', 'pending_confirmation'] as $key) {
    $labels[$key] = htmlToText(translate($key, $i18n));
}

echo json_encode([
    'success' => true,
    'total' => count($incomes),
    'mobile_navigation' => $mobileNavigation,
    'incomes' => buildIncomesPayload(
        $print ?? [],
        $sort,
        $categories,
        $folders,
        $members,
        $i18n,
        $settings['disabledToBottom'],
        $settings['showSubscriptionProgress'],
        $currencies,
        $lang
    ),
    'folders' => buildIncomeFolderStats($db, $userId, $folders ?? [], $mainCurrencyId, $currencies, $i18n),
    'labels' => $labels,
    'icons' => $icons,
    'messages' => [
        'no_matching_incomes' => htmlToText(translate('no_matching_incomes', $i18n)),
        'clear_filters' => htmlToText(translate('clear_filters', $i18n)),
        'empty_page' => htmlToText(translate('empty_page', $i18n)),
    ],
], JSON_INVALID_UTF8_SUBSTITUTE);

$db->close();
?>
