<?php

require_once 'i18n/getlang.php';
require_once __DIR__ . '/currency_rates.php';
require_once __DIR__ . '/html_text.php';
require_once __DIR__ . '/upcoming_incomes.php';

if (!function_exists('getBillingCycle')) {
    function getBillingCycle($cycle, $frequency, $i18n)
    {
        switch ($cycle) {
            case 1:
                return $frequency == 1 ? translate('Daily', $i18n) : $frequency . " " . translate('days', $i18n);
            case 2:
                return $frequency == 1 ? translate('Weekly', $i18n) : $frequency . " " . translate('weeks', $i18n);
            case 3:
                return $frequency == 1 ? translate('Monthly', $i18n) : $frequency . " " . translate('months', $i18n);
            case 4:
                return $frequency == 1 ? translate('Yearly', $i18n) : $frequency . " " . translate('years', $i18n);
            case 5:
                return translate('One-time', $i18n);
        }
    }
}

if (!function_exists('getSubscriptionProgress')) {
    function getSubscriptionProgress($cycle, $frequency, $next_payment)
    {
        if ((int) $cycle === 5) {
            return 0;
        }

        $nextPaymentDate = new DateTime($next_payment);
        $currentDate = new DateTime((new DateTime('now'))->format('Y-m-d'));

        $paymentCycleDays = getPaymentCycleDays($cycle, $frequency);

        if ($paymentCycleDays <= 0) {
            return 0;
        }

        $daysUntilNextPayment = $currentDate->diff($nextPaymentDate)->days;
        $cyclesBack = $currentDate <= $nextPaymentDate
            ? max(1, (int) ceil($daysUntilNextPayment / $paymentCycleDays))
            : 1;

        $lastPaymentDate = clone $nextPaymentDate;
        $lastPaymentDate->modify('-' . ($cyclesBack * $paymentCycleDays) . ' days');

        $daysSinceLastPayment = $lastPaymentDate->diff($currentDate)->days;
        $subscriptionProgress = ($daysSinceLastPayment / $paymentCycleDays) * 100;

        return floor($subscriptionProgress);
    }
}

if (!function_exists('getPricePerMonth')) {
    function getPricePerMonth($cycle, $frequency, $price)
    {
        $frequency = max(1, (int) $frequency);
        switch ($cycle) {
            case 1:
                return $price * (30 / $frequency);
            case 2:
                return $price * (4.35 / $frequency);
            case 3:
                return $price * (1 / $frequency);
            case 4:
                return $price / (12 * $frequency);
            case 5:
                return 0;
        }
    }
}

if (!function_exists('getPriceConverted')) {
    function getPriceConverted($price, $currency, $database)
    {
        return wallos_convert_price($price, $currency, $database);
    }
}

if (!function_exists('getSortPrice')) {
    function getSortPrice($rawPrice, $currencyId, $mainCurrencyId, $cycle, $frequency, $settings, $database)
    {
        $price = floatval($rawPrice);
        if ($currencyId != $mainCurrencyId) {
            $price = floatval(getPriceConverted($price, $currencyId, $database));
        }
        if (isset($settings['showMonthlyPrice']) && $settings['showMonthlyPrice'] === 'true') {
            $price = getPricePerMonth($cycle, $frequency, $price);
        }
        return $price;
    }
}

if (!function_exists('sortSubscriptionsByPrice')) {
    function sortSubscriptionsByPrice(&$print, $disabledToBottom)
    {
        usort($print, function ($a, $b) use ($disabledToBottom) {
            if ($disabledToBottom) {
                $byInactive = ($a['inactive'] ?? 0) <=> ($b['inactive'] ?? 0);
                if ($byInactive !== 0) {
                    return $byInactive;
                }
            }
            return ($b['sort_price'] ?? $b['price'] ?? 0) <=> ($a['sort_price'] ?? $a['price'] ?? 0);
        });
    }
}

if (!function_exists('formatPrice')) {
    function formatPrice($price, $currencyCode, $currencies)
    {
        $formattedPrice = CurrencyFormatter::format($price, $currencyCode);
        if (strstr($formattedPrice, $currencyCode)) {
            $symbol = $currencyCode;
            foreach ($currencies as $currency) {
                if ($currency['code'] === $currencyCode) {
                    if ($currency['symbol'] != "") {
                        $symbol = $currency['symbol'];
                    }
                    break;
                }
            }
            $formattedPrice = str_replace($currencyCode, $symbol, $formattedPrice);
        }
        return $formattedPrice;
    }
}

if (!function_exists('formatDate')) {
    function formatDate($date, $lang = 'en')
    {
        $currentYear = date('Y');
        $dateYear = date('Y', strtotime($date));
        $dateFormat = ($currentYear == $dateYear) ? 'MMM d' : 'MMM yyyy';

        try {
            $formatter = new IntlDateFormatter(
                $lang,
                IntlDateFormatter::SHORT,
                IntlDateFormatter::NONE,
                null,
                null,
                $dateFormat
            );
            if (!$formatter) {
                throw new Exception('Failed to create IntlDateFormatter with language: ' . $lang);
            }
        } catch (Throwable $e) {
            $formatter = new IntlDateFormatter(
                'en',
                IntlDateFormatter::SHORT,
                IntlDateFormatter::NONE,
                null,
                null,
                $dateFormat
            );
        }

        return $formatter->format(new DateTime($date));
    }
}

function prepareIncomesForDisplay($incomes, $sort, $categories, $members, $i18n, $disabledToBottom)
{
    if ($sort === "price") {
        sortSubscriptionsByPrice($incomes, $disabledToBottom === 'true');
    }

    // One-time incomes go into a dedicated section at the bottom just like one-time purchases
    usort($incomes, fn($a, $b) => ($a['one_time'] ? 1 : 0) - ($b['one_time'] ? 1 : 0));

    $currentCategory = 0;
    $currentPayerUserId = 0;
    $currentPaymentMethodId = 0;
    $oneTimeSectionShown = false;
    foreach ($incomes as $index => $income) {
        $headings = [];
        if ($income['one_time'] && !$oneTimeSectionShown) {
            $headings[] = translate('one_time_income_section', $i18n);
            $oneTimeSectionShown = true;
        }
        if ($sort == "category_id" && $income['category_id'] != $currentCategory) {
            $headings[] = $income['category_id'] == 1
                ? translate('no_category', $i18n)
                : ($categories[$income['category_id'] ?? ""]['name'] ?? "");
            $currentCategory = $income['category_id'];
        }
        if ($sort == "payer_user_id" && $income['payer_user_id'] != $currentPayerUserId) {
            $headings[] = $members[$income['payer_user_id'] ?? ""]['name'] ?? "";
            $currentPayerUserId = $income['payer_user_id'];
        }
        if ($sort == "payment_method_id" && $income['payment_method_id'] != $currentPaymentMethodId) {
            $headings[] = $income['payment_method_name'];
            $currentPaymentMethodId = $income['payment_method_id'];
        }
        $incomes[$index]['headings'] = $headings;
    }

    return $incomes;
}

function calculateIncomeFolderStats($db, $userId, $folders, $mainCurrencyId)
{
    $stats = [];
    foreach ($folders as $folderId => $folder) {
        $stats[$folderId] = ['count' => 0, 'monthly_total' => 0];
    }

    $stmt = $db->prepare("SELECT price, currency_id, cycle, frequency, inactive, folder_id FROM incomes WHERE user_id = :userId AND folder_id IS NOT NULL");
    $stmt->bindValue(':userId', $userId, SQLITE3_INTEGER);
    $result = $stmt->execute();
    while ($result && ($row = $result->fetchArray(SQLITE3_ASSOC))) {
        $folderId = $row['folder_id'];
        if (!isset($stats[$folderId])) {
            continue;
        }
        $stats[$folderId]['count']++;
        if (!$row['inactive']) {
            $price = floatval($row['price']);
            if ($row['currency_id'] != $mainCurrencyId) {
                $price = getPriceConverted($price, $row['currency_id'], $db);
            }
            $stats[$folderId]['monthly_total'] += getPricePerMonth($row['cycle'], $row['frequency'], $price);
        }
    }

    return $stats;
}

function buildIncomeFolderStats($db, $userId, $folders, $mainCurrencyId, $currencies, $i18n)
{
    $payload = [];
    foreach (calculateIncomeFolderStats($db, $userId, $folders, $mainCurrencyId) as $folderId => $stat) {
        $payload[$folderId] = [
            'meta' => $stat['count'] . ' ' . htmlToText(translate('incomes', $i18n)),
            'total' => '+' . htmlToText(formatPrice($stat['monthly_total'], $currencies[$mainCurrencyId]['code'], $currencies)),
        ];
    }

    return $payload;
}

function getIncomeCycleTitle($income, $i18n)
{
    if (!empty($income['one_time'])) {
        return $income['auto_renew']
            ? translate('auto_credit_on_date', $i18n)
            : translate('manual_confirmation', $i18n);
    }
    return $income['auto_renew']
        ? translate('automatically_renews', $i18n)
        : translate('manual_renewal', $i18n);
}

function buildIncomesPayload($incomes, $sort, $categories, $folders, $members, $i18n, $disabledToBottom, $showSubscriptionProgress, $currencies, $lang)
{
    $items = [];
    foreach (prepareIncomesForDisplay($incomes, $sort, $categories, $members, $i18n, $disabledToBottom) as $income) {
        $oneTime = (bool) $income['one_time'];
        $autoRenew = (int) $income['auto_renew'] === 1;
        $hasOriginal = isset($income['original_price']) && $income['original_price'] != $income['price'];

        $items[] = [
            'id' => (int) $income['id'],
            'name' => htmlToText($income['name']),
            'headings' => array_map('htmlToText', $income['headings']),
            'logo' => $income['logo'] !== "" ? $income['logo'] : null,
            'logo_variant' => $income['logo_variant'] ?? null,
            'logo_text_color' => $income['logo_text_color'] ?? null,
            'inactive' => (bool) $income['inactive'],
            'folder_name' => isset($income['folder_id'], $folders[$income['folder_id']]) ? htmlToText($folders[$income['folder_id']]['name']) : null,
            'folder_color' => isset($income['folder_id'], $folders[$income['folder_id']]) ? $folders[$income['folder_id']]['color'] : null,
            'one_time' => $oneTime,
            'can_toggle_received' => !$income['inactive'],
            'received_this_cycle' => !empty($income['received_this_cycle']),
            'auto_renew' => $autoRenew,
            'can_renew' => !$autoRenew && !$oneTime,
            'billing_cycle' => htmlToText($income['billing_cycle']),
            'cycle_title' => htmlToText(getIncomeCycleTitle($income, $i18n)),
            'next_payment' => formatDate($income['next_payment'], $lang),
            'price' => '+' . formatPrice($income['price'], $income['currency_code'], $currencies),
            'original_price' => $hasOriginal
                ? '+' . formatPrice($income['original_price'], $income['original_currency_code'], $currencies)
                : null,
            'payment_method_icon' => $income['payment_method_icon'] !== "" ? $income['payment_method_icon'] : null,
            'payment_method_name' => htmlToText($income['payment_method_name']),
            'progress' => ($showSubscriptionProgress === 'true' && !$income['inactive'] && !$oneTime)
                ? min(100, $income['progress'])
                : null,
        ];
    }

    return $items;
}

function printIncomes($incomes, $sort, $categories, $folders, $members, $i18n, $colorTheme, $imagePath, $disabledToBottom, $mobileNavigation, $showSubscriptionProgress, $currencies, $lang)
{
    $incomes = prepareIncomesForDisplay($incomes, $sort, $categories, $members, $i18n, $disabledToBottom);

    foreach ($incomes as $income) {
        foreach ($income['headings'] as $heading) {
            ?>
            <div class="subscription-list-title">
                <?= htmlSafe($heading) ?>
            </div>
            <?php
        }
        ?>
        <div class="subscription-container">
            <?php
            if ($mobileNavigation === 'true') {
                ?>
                <div class="mobile-actions" data-id="<?= $income['id'] ?>">
                    <button class="mobile-action-clone"></button>
                    <button class="mobile-action-clone" onClick="cloneIncome(event, <?= $income['id'] ?>)">
                        <?php include $imagePath . "images/siteicons/svg/mobile-menu/clone.php"; ?>
                        <?= translate('clone', $i18n) ?>
                    </button>
                    <button class="mobile-action-delete" onClick="deleteIncome(event, <?= $income['id'] ?>)">
                        <?php include $imagePath . "images/siteicons/svg/mobile-menu/delete.php"; ?>
                        <?= translate('delete', $i18n) ?>
                    </button>
                    <?php
                    if ($income['auto_renew'] != 1 && !$income['one_time']) {
                        ?>
                        <button class="mobile-action-renew" onClick="renewIncome(event, <?= $income['id'] ?>)">
                            <?php include $imagePath . "images/siteicons/svg/mobile-menu/renew.php"; ?>
                            <?= translate('renew', $i18n) ?>
                        </button>
                        <?php
                    }
                    if (!$income['inactive'] && empty($income['received_this_cycle'])) {
                        ?>
                        <button class="mobile-action-paid" onClick="markIncomeReceived(event, <?= $income['id'] ?>)">
                            <?php include $imagePath . "images/siteicons/svg/mobile-menu/paid.php"; ?>
                            <?= translate('received', $i18n) ?>
                        </button>
                        <?php
                    }
                    ?>
                    <button class="mobile-action-edit" onClick="openEditIncome(event, <?= $income['id'] ?>)">
                        <?php include $imagePath . "images/siteicons/svg/mobile-menu/edit.php"; ?>
                        <?= translate('edit', $i18n) ?>
                    </button>
                </div>
                <?php
            }

            $extraClasses = " income-card";
            if ($income['inactive']) {
                $extraClasses .= " inactive";
            }
            if ($income['auto_renew'] != 1) {
                $extraClasses .= " manual";
            }
            if (!empty($income['received_this_cycle'])) {
                $extraClasses .= " paid";
            }

            $folderStyle = "";
            $folderId = $income['folder_id'] ?? null;
            if ($folderId !== null && isset($folders[$folderId])) {
                $extraClasses .= " in-folder";
                $folderStyle = " style=\"--folder-color: " . htmlspecialchars($folders[$folderId]['color']) . "\" title=\"" . translate('folder', $i18n) . ": " . htmlSafe($folders[$folderId]['name']) . "\"";
            }

            $hasLogo = $income['logo'] != "";
            ?>

            <label class="bulk-select">
                <input type="checkbox" class="bulk-select-checkbox" value="<?= $income['id'] ?>"
                    onChange="updateBulkSelection()">
            </label>
            <div class="subscription<?= $extraClasses ?>"<?= $folderStyle ?>
                onClick="showIncomeDetails(event, <?= $income['id'] ?>)" data-id="<?= $income['id'] ?>"
                data-name="<?= htmlSafe($income['name']) ?>">
                <div class="subscription-main">
                    <span class="logo <?= !$hasLogo ? 'hideOnMobile' : '' ?>">
                        <?php
                        if ($hasLogo) {
                            echo renderThemedLogoImg($income['logo'], $income['logo_variant'] ?? null, $income['logo_text_color'] ?? null);
                        } else {
                            include $imagePath . "images/siteicons/svg/logo.php";
                        }
                        ?>
                    </span>
                    <span class="name <?= $hasLogo ? 'hideOnMobile' : '' ?>">
                        <span class="income-name-text"><?= htmlSafe($income['name']) ?></span>
                        <?php if (!$income['inactive'] && ($income['one_time'] || !$income['auto_renew'])) { ?>
                            <?php if (!empty($income['received_this_cycle'])) { ?>
                                <span class="income-status-pill received"><?= translate('received', $i18n) ?></span>
                            <?php } elseif ($income['one_time'] && !$income['auto_renew']) { ?>
                                <span class="income-status-pill pending"><?= translate('pending_confirmation', $i18n) ?></span>
                            <?php } ?>
                        <?php } ?>
                    </span>
                    <span class="cycle" title="<?= htmlSafe(getIncomeCycleTitle($income, $i18n)) ?>">
                        <?php
                        if ($income['auto_renew']) {
                            include $imagePath . "images/siteicons/svg/automatic.php";
                        } else {
                            include $imagePath . "images/siteicons/svg/manual.php";
                        }
                        ?>
                        <?= $income['billing_cycle'] ?>
                    </span>
                    <span class="next"><?= formatDate($income['next_payment'], $lang) ?></span>
                    <span class="price">
                        <span class="value income-amount">
                            +<?= formatPrice($income['price'], $income['currency_code'], $currencies) ?>
                            <?php
                            if (isset($income['original_price']) && $income['original_price'] != $income['price']) {
                                ?>
                                <span class="original_price">(+<?= formatPrice($income['original_price'], $income['original_currency_code'], $currencies) ?>)</span>
                                <?php
                            }
                            ?>
                        </span>
                    </span>
                    <span class="payment_method">
                        <?php if (!empty($income['payment_method_icon'])) { ?>
                            <img src="<?= $income['payment_method_icon'] ?>"
                                title="<?= htmlSafe(translate('payout_method', $i18n) . ': ' . $income['payment_method_name']) ?>" />
                        <?php } ?>
                    </span>
                    <?php
                    $desktopMenuButtonClass = $mobileNavigation === "true" ? "mobileNavigationHideOnMobile" : "";
                    ?>
                    <button type="button" class="actions-expand <?= $desktopMenuButtonClass ?>"
                        onClick="expandActions(event, <?= $income['id'] ?>)">
                        <i class="fas fa-ellipsis-v"></i>
                    </button>
                    <ul class="actions">
                        <li class="edit" title="<?= translate('edit_income', $i18n) ?>"
                            onClick="openEditIncome(event, <?= $income['id'] ?>)">
                            <i class="fa-solid fa-pen-to-square"></i>
                            <?= translate('edit_income', $i18n) ?>
                        </li>
                        <li class="delete" title="<?= translate('delete', $i18n) ?>"
                            onClick="deleteIncome(event, <?= $income['id'] ?>)">
                            <i class="fa-solid fa-trash-can"></i>
                            <?= translate('delete', $i18n) ?>
                        </li>
                        <li class="clone" title="<?= translate('clone', $i18n) ?>"
                            onClick="cloneIncome(event, <?= $income['id'] ?>)">
                            <i class="fa-solid fa-copy"></i>
                            <?= translate('clone', $i18n) ?>
                        </li>
                        <?php
                        if ($income['auto_renew'] != 1 && !$income['one_time']) {
                            ?>
                            <li class="renew" title="<?= translate('renew', $i18n) ?>"
                                onClick="renewIncome(event, <?= $income['id'] ?>)">
                                <i class="fa-solid fa-rotate-right"></i>
                                <?= translate('renew', $i18n) ?>
                            </li>
                            <?php
                        }
                        if (!$income['inactive']) {
                            if (empty($income['received_this_cycle'])) {
                                ?>
                                <li class="mark-paid" title="<?= translate('mark_as_received', $i18n) ?>"
                                    onClick="markIncomeReceived(event, <?= $income['id'] ?>)">
                                    <i class="fa-solid fa-circle-check"></i>
                                    <?= translate('mark_as_received', $i18n) ?>
                                </li>
                                <?php
                            } else {
                                ?>
                                <li class="mark-paid" title="<?= translate('mark_as_unreceived', $i18n) ?>"
                                    onClick="unmarkIncomeReceived(event, <?= $income['id'] ?>)">
                                    <i class="fa-regular fa-circle-xmark"></i>
                                    <?= translate('mark_as_unreceived', $i18n) ?>
                                </li>
                                <?php
                            }
                        }
                        ?>
                    </ul>
                </div>
                <div class="subscription-back" inert>
                    <div class="subscription-back-header">
                        <span class="subscription-back-title"><?= htmlSafe($income['name']) ?></span>
                        <button type="button" class="subscription-back-close"
                            onClick="event.stopPropagation(); unflipCard(<?= $income['id'] ?>)"
                            title="<?= translate('cancel', $i18n) ?>">
                            <i class="fa-solid fa-xmark"></i>
                        </button>
                    </div>
                    <button type="button" class="back-action"
                        onClick="unflipCard(<?= $income['id'] ?>); openEditIncome(event, <?= $income['id'] ?>)">
                        <i class="fa-solid fa-pen-to-square"></i>
                        <?= translate('edit', $i18n) ?>
                    </button>
                    <button type="button" class="back-action"
                        onClick="unflipCard(<?= $income['id'] ?>); cloneIncome(event, <?= $income['id'] ?>)">
                        <i class="fa-solid fa-copy"></i>
                        <?= translate('clone', $i18n) ?>
                    </button>
                    <?php
                    if ($income['auto_renew'] != 1 && !$income['one_time']) {
                        ?>
                        <button type="button" class="back-action"
                            onClick="unflipCard(<?= $income['id'] ?>); renewIncome(event, <?= $income['id'] ?>)">
                            <i class="fa-solid fa-rotate-right"></i>
                            <?= translate('renew', $i18n) ?>
                        </button>
                        <?php
                    }
                    ?>
                    <button type="button" class="back-action delete"
                        onClick="unflipCard(<?= $income['id'] ?>); deleteIncome(event, <?= $income['id'] ?>)">
                        <i class="fa-solid fa-trash-can"></i>
                        <?= translate('delete', $i18n) ?>
                    </button>
                </div>
            </div>
            <?php
            if ($showSubscriptionProgress === 'true' && !$income['inactive'] && !$income['one_time']) {
                $progress = $income['progress'] > 100 ? 100 : $income['progress'];
                ?>
                <div class="subscription-progress-container">
                    <span class="subscription-progress income-progress" style="width: <?= $progress ?>%;"></span>
                </div>
                <?php
            }
            ?>
        </div>
        <?php
    }
}

$query = "SELECT main_currency FROM user WHERE id = :userId";
$stmt = $db->prepare($query);
$stmt->bindValue(':userId', $userId, SQLITE3_INTEGER);
$result = $stmt->execute();
$row = $result->fetchArray(SQLITE3_ASSOC);
if ($row !== false) {
    $mainCurrencyId = $row['main_currency'];
} else {
    $mainCurrencyId = $currencies[1]['id'];
}

?>
