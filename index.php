<?php

require_once 'includes/header.php';
require_once 'includes/getdbkeys.php';
require_once 'includes/logo_theme_variant.php';
require_once 'includes/html_text.php';
require_once 'includes/upcoming_payments.php';
require_once 'includes/upcoming_incomes.php';
require_once 'includes/upcoming_cancellations.php';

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
        $lang = 'en';
        $formatter = new IntlDateFormatter(
            $lang,
            IntlDateFormatter::SHORT,
            IntlDateFormatter::NONE,
            null,
            null,
            $dateFormat
        );
    }

    return $formatter->format(new DateTime($date));
}

// Get the first name of the user
$stmt = $db->prepare("SELECT username, firstname FROM user WHERE id = :userId");
$stmt->bindValue(':userId', $userId, SQLITE3_INTEGER);
$result = $stmt->execute();
$user = $result->fetchArray(SQLITE3_ASSOC);
$first_name = $user['firstname'] ?? $user['username'] ?? '';

// Fetch the enabled subscriptions up for payment using the user's dashboard setting.
$upcomingSubscriptions = get_upcoming_payments(
    $db,
    $userId,
    $settings['upcoming_payments_limit'] ?? 3
);

// Fetch enabled subscriptions with manual renewal that are overdue (excluding already-paid ones)
$stmt = $db->prepare("SELECT id, logo, logo_text_color, logo_variant, name, price, currency_id, next_payment, inactive, auto_renew, cycle, frequency, paid_at FROM subscriptions WHERE user_id = :userId AND next_payment < date('now') AND auto_renew = 0 AND inactive = 0 AND cycle != 5 ORDER BY next_payment ASC");
$stmt->bindValue(':userId', $userId, SQLITE3_INTEGER);
$result = $stmt->execute();
$overdueSubscriptions = [];
while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
    if (!isPaidThisCycle($row['paid_at'] ?? null, $row['cycle'], $row['frequency'], $row['next_payment'])) {
        $overdueSubscriptions[] = $row;
    }
}
$hasOverdueSubscriptions = !empty($overdueSubscriptions);

$upcomingIncomes = [];
$overdueIncomes = [];
if ($db->querySingle("SELECT COUNT(*) FROM sqlite_master WHERE type='table' AND name='incomes'") > 0) {
    $upcomingIncomes = get_upcoming_incomes(
        $db,
        $userId,
        $settings['upcoming_payments_limit'] ?? 3
    );
    $overdueIncomes = get_overdue_incomes($db, $userId);
}
$hasOverdueIncomes = !empty($overdueIncomes);

$upcomingCancellations = get_upcoming_cancellations($db, $userId);
$hasUpcomingCancellations = !empty($upcomingCancellations);

require_once 'includes/stats_calculations.php';

// Get AI Recommendations for user
$stmt = $db->prepare("SELECT * FROM ai_recommendations WHERE user_id = :userId");
$stmt->bindValue(':userId', $userId, SQLITE3_INTEGER);
$result = $stmt->execute();
$aiRecommendations = [];
while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
    $aiRecommendations[] = $row;
}
?>

<section class="contain dashboard">
    <?php
        if ($isAdmin && $settings['update_notification']) {
            if (!is_null($settings['latest_version'])) {
                $latestVersion = $settings['latest_version'];
                if (version_compare($version, $latestVersion) == -1) {
                    ?>
                    <div class="update-banner">
                        <div class="update-banner-icon">
                            <i class="fa-solid fa-arrow-up"></i>
                        </div>
                        <div class="update-banner-text">
                            <strong><?= translate('new_version_available', $i18n) ?></strong>
                            <span>
                                <?= translate('current_version', $i18n) ?>: <?= htmlspecialchars($version) ?>
                                <i class="fa-solid fa-arrow-right"></i>
                                <b><?= htmlspecialchars($latestVersion) ?></b>
                            </span>
                        </div>
                        <a class="update-banner-link"
                            href="https://github.com/ellite/Wallos/releases/tag/<?= htmlspecialchars($latestVersion) ?>"
                            target="_blank" title="<?= translate('external_url', $i18n) ?>" rel="noreferrer">
                            <?= translate('release_notes', $i18n) ?>
                            <i class="fa-solid fa-arrow-up-right-from-square"></i>
                        </a>
                    </div>
                    <?php
                }
            }
        }
        if ($demoMode) {
            ?>
            <div class="demo-banner">
            Running in <b>Demo Mode</b>, certain actions and settings are disabled.<br>
            The database will be reset every 120 minutes.
            </div>
            <?php
        }
    ?>
    <h1><?= translate('hello', $i18n) ?> <?= htmlspecialchars($first_name) ?></h1>

    <?php if ($hasOverdueSubscriptions) { ?>
        <div class="overdue-subscriptions">
            <h2><?= translate('overdue_renewals', $i18n) ?></h2>
            <div class="dashboard-subscriptions-container">
                <div class="dashboard-subscriptions-list">
                    <?php
                    foreach ($overdueSubscriptions as $subscription) {
                        $subscriptionName = htmlSafe($subscription['name']);
                        $subscriptionDisplayNextPayment = formatDate($subscription['next_payment'], $lang);
                        $subscriptionDisplay = get_dashboard_display_price($subscription['price'], $subscription['currency_id'], $userData['main_currency'], $settings, $db, $userId);
                        $subscriptionDisplayPrice = formatPrice($subscriptionDisplay['price'], $currencies[$subscriptionDisplay['currency_id']]['code'], $currencies);
                        $subscriptionDisplayOriginalPrice = $subscriptionDisplay['original_price'] !== null
                            ? formatPrice($subscriptionDisplay['original_price'], $currencies[$subscriptionDisplay['original_currency_id']]['code'], $currencies)
                            : null;
                        ?>
                        <div class="subscription-item" onClick="showSubscriptionDetails(event, <?= $subscription['id'] ?>)" data-id="<?= $subscription['id'] ?>">
                            <?php
                            if (empty($subscription['logo'])) {
                                ?>
                                <p class="subscription-item-title"><?= $subscriptionName ?></p>
                                <?php
                            } else {
                                $subscriptionLogoSrc = "images/uploads/logos/" . $subscription['logo'];
                                $subscriptionLogoVariantSrc = !empty($subscription['logo_variant']) ? "images/uploads/logos/" . $subscription['logo_variant'] : null;
                                echo renderThemedLogoImg($subscriptionLogoSrc, $subscriptionLogoVariantSrc, $subscription['logo_text_color'] ?? null, 'subscription-item-logo', 'alt="' . $subscriptionName . ' logo" title="' . $subscriptionName . '"');
                            }
                            ?>
                            <div class="subscription-item-info">
                                <p class="subscription-item-date"> <?= $subscriptionDisplayNextPayment ?></p>
                                <p class="subscription-item-price"> <?= $subscriptionDisplayPrice ?><?php if ($subscriptionDisplayOriginalPrice !== null) { ?> <span class="original_price">(<?= $subscriptionDisplayOriginalPrice ?>)</span><?php } ?></p>
                            </div>
                        </div>
                        <?php
                    }
                    ?>
                </div>
            </div>
        </div>
    <?php } ?>

    <?php if ($hasOverdueIncomes) { ?>
        <div class="overdue-subscriptions">
            <h2><?= translate('overdue_incomes', $i18n) ?></h2>
            <div class="dashboard-subscriptions-container">
                <div class="dashboard-subscriptions-list">
                    <?php
                    foreach ($overdueIncomes as $income) {
                        $incomeName = htmlSafe($income['name']);
                        $incomeDisplayDate = formatDate($income['next_payment'], $lang);
                        $incomeDisplay = get_dashboard_display_price($income['price'], $income['currency_id'], $userData['main_currency'], $settings, $db, $userId);
                        $incomeDisplayPrice = '+' . formatPrice($incomeDisplay['price'], $currencies[$incomeDisplay['currency_id']]['code'], $currencies);
                        $incomeDisplayOriginalPrice = $incomeDisplay['original_price'] !== null
                            ? formatPrice($incomeDisplay['original_price'], $currencies[$incomeDisplay['original_currency_id']]['code'], $currencies)
                            : null;
                        ?>
                        <div class="subscription-item income-item" onClick="showIncomeDetails(event, <?= $income['id'] ?>)" data-id="<?= $income['id'] ?>">
                            <?php
                            if (empty($income['logo'])) {
                                ?>
                                <p class="subscription-item-title"><?= $incomeName ?></p>
                                <?php
                            } else {
                                $incomeLogoSrc = "images/uploads/logos/" . $income['logo'];
                                $incomeLogoVariantSrc = !empty($income['logo_variant']) ? "images/uploads/logos/" . $income['logo_variant'] : null;
                                echo renderThemedLogoImg($incomeLogoSrc, $incomeLogoVariantSrc, $income['logo_text_color'] ?? null, 'subscription-item-logo', 'alt="' . $incomeName . ' logo" title="' . $incomeName . '"');
                            }
                            ?>
                            <div class="subscription-item-info">
                                <p class="subscription-item-date"><?= $incomeDisplayDate ?></p>
                                <p class="subscription-item-price"><?= $incomeDisplayPrice ?><?php if ($incomeDisplayOriginalPrice !== null) { ?> <span class="original_price">(<?= $incomeDisplayOriginalPrice ?>)</span><?php } ?></p>
                            </div>
                        </div>
                        <?php
                    }
                    ?>
                </div>
            </div>
        </div>
    <?php } ?>

    <div class="upcoming-subscriptions">
        <h2><?= translate('upcoming_payments', $i18n) ?></h2>
        <div class="dashboard-subscriptions-container">
            <div class="dashboard-subscriptions-list">
                <?php
                if (empty($upcomingSubscriptions)) {
                    ?>
                    <p><?= translate('no_upcoming_payments', $i18n) ?></p>
                    <?php
                } else {
                    foreach ($upcomingSubscriptions as $subscription) {
                        $subscriptionName = htmlSafe($subscription['name']);
                        $subscriptionDisplayNextPayment = formatDate($subscription['next_payment'], $lang);
                        $subscriptionDisplay = get_dashboard_display_price($subscription['price'], $subscription['currency_id'], $userData['main_currency'], $settings, $db, $userId);
                        $subscriptionDisplayPrice = formatPrice($subscriptionDisplay['price'], $currencies[$subscriptionDisplay['currency_id']]['code'], $currencies);
                        $subscriptionDisplayOriginalPrice = $subscriptionDisplay['original_price'] !== null
                            ? formatPrice($subscriptionDisplay['original_price'], $currencies[$subscriptionDisplay['original_currency_id']]['code'], $currencies)
                            : null;
                        ?>
                        <div class="subscription-item" onClick="showSubscriptionDetails(event, <?= $subscription['id'] ?>)" data-id="<?= $subscription['id'] ?>">
                            <?php
                            if (empty($subscription['logo'])) {
                                ?>
                                <p class="subscription-item-title"><?= $subscriptionName ?></p>
                                <?php
                            } else {
                                $subscriptionLogoSrc = "images/uploads/logos/" . $subscription['logo'];
                                $subscriptionLogoVariantSrc = !empty($subscription['logo_variant']) ? "images/uploads/logos/" . $subscription['logo_variant'] : null;
                                echo renderThemedLogoImg($subscriptionLogoSrc, $subscriptionLogoVariantSrc, $subscription['logo_text_color'] ?? null, 'subscription-item-logo', 'alt="' . $subscriptionName . ' logo" title="' . $subscriptionName . '"');
                            }
                            ?>
                            <div class="subscription-item-info">
                                <p class="subscription-item-date"> <?= $subscriptionDisplayNextPayment ?></p>
                                <p class="subscription-item-price"> <?= $subscriptionDisplayPrice ?><?php if ($subscriptionDisplayOriginalPrice !== null) { ?> <span class="original_price">(<?= $subscriptionDisplayOriginalPrice ?>)</span><?php } ?></p>
                            </div>
                        </div>
                        <?php
                    }
                }
                ?>
            </div>
        </div>

        <?php if (!empty($upcomingIncomes) || !empty($incomes)) { ?>
            <div class="upcoming-incomes">
                <h2><?= translate('upcoming_incomes', $i18n) ?></h2>
                <div class="dashboard-subscriptions-container">
                    <div class="dashboard-subscriptions-list">
                        <?php
                        if (empty($upcomingIncomes)) {
                            ?>
                            <p><?= translate('no_upcoming_incomes', $i18n) ?></p>
                            <?php
                        } else {
                            foreach ($upcomingIncomes as $income) {
                                $incomeName = htmlSafe($income['name']);
                                $incomeDisplayDate = formatDate($income['next_payment'], $lang);
                                $incomeDisplay = get_dashboard_display_price($income['price'], $income['currency_id'], $userData['main_currency'], $settings, $db, $userId);
                                $incomeDisplayPrice = '+' . formatPrice($incomeDisplay['price'], $currencies[$incomeDisplay['currency_id']]['code'], $currencies);
                                $incomeDisplayOriginalPrice = $incomeDisplay['original_price'] !== null
                                    ? formatPrice($incomeDisplay['original_price'], $currencies[$incomeDisplay['original_currency_id']]['code'], $currencies)
                                    : null;
                                ?>
                                <div class="subscription-item income-item" onClick="showIncomeDetails(event, <?= $income['id'] ?>)" data-id="<?= $income['id'] ?>">
                                    <?php
                                    if (empty($income['logo'])) {
                                        ?>
                                        <p class="subscription-item-title"><?= $incomeName ?></p>
                                        <?php
                                    } else {
                                        $incomeLogoSrc = "images/uploads/logos/" . $income['logo'];
                                        $incomeLogoVariantSrc = !empty($income['logo_variant']) ? "images/uploads/logos/" . $income['logo_variant'] : null;
                                        echo renderThemedLogoImg($incomeLogoSrc, $incomeLogoVariantSrc, $income['logo_text_color'] ?? null, 'subscription-item-logo', 'alt="' . $incomeName . ' logo" title="' . $incomeName . '"');
                                    }
                                    ?>
                                    <div class="subscription-item-info">
                                        <p class="subscription-item-date"><?= $incomeDisplayDate ?></p>
                                        <p class="subscription-item-price"><?= $incomeDisplayPrice ?><?php if ($incomeDisplayOriginalPrice !== null) { ?> <span class="original_price">(<?= $incomeDisplayOriginalPrice ?>)</span><?php } ?></p>
                                    </div>
                                </div>
                                <?php
                            }
                        }
                        ?>
                    </div>
                </div>
            </div>
        <?php } ?>

        <?php if ($hasUpcomingCancellations) { ?>
            <div class="cancellation-subscriptions">
                <h2><?= translate('upcoming_cancellations', $i18n) ?></h2>
                <div class="dashboard-subscriptions-container">
                    <div class="dashboard-subscriptions-list">
                        <?php
                        foreach ($upcomingCancellations as $subscription) {
                            $subscriptionName = htmlSafe($subscription['name']);
                            $subscriptionDisplayCancellationDate = formatDate($subscription['cancellation_date'], $lang);
                            $subscriptionDisplay = get_dashboard_display_price($subscription['price'], $subscription['currency_id'], $userData['main_currency'], $settings, $db, $userId);
                            $subscriptionDisplayPrice = formatPrice($subscriptionDisplay['price'], $currencies[$subscriptionDisplay['currency_id']]['code'], $currencies);
                            $subscriptionDisplayOriginalPrice = $subscriptionDisplay['original_price'] !== null
                                ? formatPrice($subscriptionDisplay['original_price'], $currencies[$subscriptionDisplay['original_currency_id']]['code'], $currencies)
                                : null;
                            ?>
                            <div class="subscription-item" onClick="showSubscriptionDetails(event, <?= $subscription['id'] ?>)" data-id="<?= $subscription['id'] ?>">
                                <?php
                                if (empty($subscription['logo'])) {
                                    ?>
                                    <p class="subscription-item-title"><?= $subscriptionName ?></p>
                                    <?php
                                } else {
                                    $subscriptionLogoSrc = "images/uploads/logos/" . $subscription['logo'];
                                    $subscriptionLogoVariantSrc = !empty($subscription['logo_variant']) ? "images/uploads/logos/" . $subscription['logo_variant'] : null;
                                    echo renderThemedLogoImg($subscriptionLogoSrc, $subscriptionLogoVariantSrc, $subscription['logo_text_color'] ?? null, 'subscription-item-logo', 'alt="' . $subscriptionName . ' logo" title="' . $subscriptionName . '"');
                                }
                                ?>
                                <div class="subscription-item-info">
                                    <p class="subscription-item-date"> <?= $subscriptionDisplayCancellationDate ?></p>
                                    <p class="subscription-item-price"> <?= $subscriptionDisplayPrice ?><?php if ($subscriptionDisplayOriginalPrice !== null) { ?> <span class="original_price">(<?= $subscriptionDisplayOriginalPrice ?>)</span><?php } ?></p>
                                </div>
                            </div>
                            <?php
                        }
                        ?>
                    </div>
                </div>
            </div>
        <?php } ?>

        <?php if (!empty($aiRecommendations)) { ?>
            <div class="ai-recommendations">
                <h2><?= translate('ai_recommendations', $i18n) ?></h2>
                <div class="ai-recommendations-container">
                    <ul class="ai-recommendations-list">
                        <?php foreach ($aiRecommendations as $key => $recommendation) { ?>
                            <li class="ai-recommendation-item" data-id="<?= $recommendation['id'] ?>">
                                <div class="ai-recommendation-header">
                                    <h3>
                                        <span><?= ($key + 1) . ". " ?></span>
                                        <?= htmlspecialchars($recommendation['title']) ?>
                                    </h3>
                                    <span class="item-arrow-down fa fa-caret-down"></span>
                                </div>
                                <p class="collapsible"><?= htmlspecialchars($recommendation['description']) ?></p>
                                <p class="ai-recommendation-savings">
                                    <?= htmlspecialchars($recommendation['savings']) ?>
                                    <span>
                                        <a href="#" class="delete-ai-recommendation" title="<?= translate('delete', $i18n) ?>">
                                            <i class="fa fa-trash"></i>
                                        </a>
                                    </span>
                                </p>
                            </li>
                        <?php } ?>
                    </ul>
                </div>
            </div>
        <?php } ?>

        <?php
        // The payment-period card measures a different window from the calendar
        // month, so it does not replace the month-end figure. Decide once
        // whether that card renders, and show "amount due this month" in
        // exactly one of the two cards.
        $showPeriodBlock = $periodScopesStatistics || (isset($periodBudget) && $periodBudget > 0);
        ?>
        <?php if (isset($totalCostPerMonth)) { ?>
            <div class="budget-subscriptions">
                <h2><?= translate('monthly_budget', $i18n) ?></h2>
                <div class="dashboard-subscriptions-container">
                    <div class="dashboard-subscriptions-list">
                        <div class="subscription-item thin">
                            <p class="subscription-item-title"><?= translate("monthly_cost", $i18n) ?></p>
                            <div class="subscription-item-info">
                                <p class="subscription-item-value">
                                    <?= CurrencyFormatter::format($totalCostPerMonth, $currencies[$userData['main_currency']]['code']) ?>
                                </p>
                            </div>
                        </div>
                        <?php if (!$showPeriodBlock) { ?>
                            <div class="subscription-item thin">
                                <p class="subscription-item-title"><?= translate("amount_due", $i18n) ?></p>
                                <div class="subscription-item-info">
                                    <p class="subscription-item-value">
                                        <?= CurrencyFormatter::format($amountDueThisMonth, $currencies[$userData['main_currency']]['code']) ?>
                                    </p>
                                </div>
                            </div>
                        <?php } ?>
                        <?php if (isset($monthlyBudget) && $monthlyBudget > 0) { ?>
                            <div class="subscription-item thin">
                                <p class="subscription-item-title"><?= translate("budget", $i18n) ?></p>
                                <div class="subscription-item-info">
                                    <p class="subscription-item-value">
                                        <?= formatPrice($monthlyBudget, $currencies[$userData['main_currency']]['code'], $currencies) ?>
                                    </p>
                                </div>
                            </div>
                            <?php if (isset($monthlyBudgetUsed)) { ?>
                                <div class="subscription-item thin">
                                    <p class="subscription-item-title"><?= translate("budget_used", $i18n) ?></p>
                                    <div class="subscription-item-info">
                                        <p class="subscription-item-value">
                                            <?= number_format($monthlyBudgetUsed, 2) ?>%
                                        </p>
                                    </div>
                                </div>
                            <?php } ?>
                            <div class="subscription-item thin">
                                <p class="subscription-item-title"><?= translate("budget_remaining", $i18n) ?></p>
                                <div class="subscription-item-info">
                                    <p class="subscription-item-value">
                                        <?= formatPrice($monthlyBudgetLeft, $currencies[$userData['main_currency']]['code'], $currencies) ?>
                                    </p>
                                </div>
                            </div>
                            <?php if (isset($monthlyOverBudgetAmount) && $monthlyOverBudgetAmount > 0) { ?>
                                <div class="subscription-item thin">
                                    <p class="subscription-item-title"><?= translate("over_budget", $i18n) ?></p>
                                    <div class="subscription-item-info">
                                        <p class="subscription-item-value">
                                            <?= formatPrice($monthlyOverBudgetAmount, $currencies[$userData['main_currency']]['code'], $currencies) ?>
                                        </p>
                                    </div>
                                </div>
                            <?php } ?>
                        <?php } ?>
                    </div>
                </div>
            </div>
        <?php } ?>

        <?php
        if ($showPeriodBlock) { ?>
            <div class="budget-subscriptions">
                <h2><?= translate(isset($periodBudget) && $periodBudget > 0 ? 'period_budget' : 'payment_period', $i18n) ?></h2>
                <?php if (isset($budgetPeriodLabel)) { ?>
                    <p class="header-subtitle"><?= translate('current_period', $i18n) ?>: <?= htmlspecialchars($budgetPeriodLabel, ENT_QUOTES, 'UTF-8') ?></p>
                <?php } ?>
                <div class="dashboard-subscriptions-container">
                    <div class="dashboard-subscriptions-list">
                        <div class="subscription-item thin">
                            <p class="subscription-item-title"><?= translate("amount_needed_this_period", $i18n) ?></p>
                            <div class="subscription-item-info">
                                <p class="subscription-item-value">
                                    <?= CurrencyFormatter::format($amountNeededThisPeriod, $currencies[$userData['main_currency']]['code']) ?>
                                </p>
                            </div>
                        </div>
                        <div class="subscription-item thin">
                            <p class="subscription-item-title"><?= translate("amount_due", $i18n) ?></p>
                            <div class="subscription-item-info">
                                <p class="subscription-item-value">
                                    <?= CurrencyFormatter::format($amountDueThisMonth, $currencies[$userData['main_currency']]['code']) ?>
                                </p>
                            </div>
                        </div>
                        <?php if (isset($periodBudget) && $periodBudget > 0) { ?>
                            <div class="subscription-item thin">
                                <p class="subscription-item-title"><?= translate("budget", $i18n) ?></p>
                                <div class="subscription-item-info">
                                    <p class="subscription-item-value">
                                        <?= formatPrice($periodBudget, $currencies[$userData['main_currency']]['code'], $currencies) ?>
                                    </p>
                                </div>
                            </div>
                        <?php } ?>
                        <?php if (isset($periodBudgetUsed)) { ?>
                            <div class="subscription-item thin">
                                <p class="subscription-item-title"><?= translate("budget_used", $i18n) ?></p>
                                <div class="subscription-item-info">
                                    <p class="subscription-item-value">
                                        <?= number_format($periodBudgetUsed, 2) ?>%
                                    </p>
                                </div>
                            </div>
                        <?php } ?>
                        <?php if (isset($periodBudgetLeft)) { ?>
                            <div class="subscription-item thin">
                                <p class="subscription-item-title"><?= translate("budget_remaining", $i18n) ?></p>
                                <div class="subscription-item-info">
                                    <p class="subscription-item-value">
                                        <?= formatPrice($periodBudgetLeft, $currencies[$userData['main_currency']]['code'], $currencies) ?>
                                    </p>
                                </div>
                            </div>
                        <?php } ?>
                        <?php if (isset($periodOverBudgetAmount) && $periodOverBudgetAmount > 0) { ?>
                            <div class="subscription-item thin">
                                <p class="subscription-item-title"><?= translate("over_budget", $i18n) ?></p>
                                <div class="subscription-item-info">
                                    <p class="subscription-item-value">
                                        <?= formatPrice($periodOverBudgetAmount, $currencies[$userData['main_currency']]['code'], $currencies) ?>
                                    </p>
                                </div>
                            </div>
                        <?php } ?>
                        <?php if (!empty($totalIncomeInFullPeriod) && $totalIncomeInFullPeriod > 0) { ?>
                            <div class="subscription-item thin">
                                <p class="subscription-item-title"><?= translate("expected_income_this_period", $i18n) ?></p>
                                <div class="subscription-item-info">
                                    <p class="subscription-item-value income-amount">
                                        +<?= CurrencyFormatter::format($expectedIncomeThisPeriod, $currencies[$userData['main_currency']]['code']) ?>
                                    </p>
                                </div>
                            </div>
                            <div class="subscription-item thin">
                                <p class="subscription-item-title"><?= translate("net_balance", $i18n) ?></p>
                                <div class="subscription-item-info">
                                    <p class="subscription-item-value <?= $netPeriodBalance >= 0 ? 'balance-positive' : 'balance-negative' ?>">
                                        <?= ($netPeriodBalance >= 0 ? '+' : '-') . CurrencyFormatter::format(abs($netPeriodBalance), $currencies[$userData['main_currency']]['code']) ?>
                                    </p>
                                </div>
                            </div>
                        <?php } ?>
                    </div>
                </div>
            </div>
        <?php } ?>
    </div>

    <?php if (isset($activeSubscriptions) && $activeSubscriptions > 0) { ?>
        <div class="current-subscriptions">
            <h2><?= translate('your_subscriptions', $i18n) ?></h2>
            <div class="dashboard-subscriptions-container">
                <div class="dashboard-subscriptions-list">
                    <div class="subscription-item thin">
                        <p class="subscription-item-title"><?= translate('active_subscriptions', $i18n) ?></p>
                        <div class="subscription-item-info">
                            <p class="subscription-item-value"><?= $activeSubscriptions ?></p>
                        </div>
                    </div>

                    <?php if (isset($totalCostPerMonth)) { ?>
                        <div class="subscription-item thin">
                            <p class="subscription-item-title"><?= translate('monthly_cost', $i18n) ?></p>
                            <div class="subscription-item-info">
                                <p class="subscription-item-value">
                                    <?= CurrencyFormatter::format($totalCostPerMonth, $currencies[$userData['main_currency']]['code']) ?>
                                </p>
                            </div>
                        </div>
                    <?php } ?>

                    <?php if (isset($totalCostPerYear)) { ?>
                        <div class="subscription-item thin">
                            <p class="subscription-item-title"><?= translate('yearly_cost', $i18n) ?></p>
                            <div class="subscription-item-info">
                                <p class="subscription-item-value">
                                    <?= CurrencyFormatter::format($totalCostPerYear, $currencies[$userData['main_currency']]['code']) ?>
                                </p>
                            </div>
                        </div>
                    <?php } ?>
                </div>
            </div>
        </div>
    <?php } ?>

    <?php if (!empty($incomes)) { ?>
        <div class="current-subscriptions current-incomes">
            <h2><?= translate('your_income', $i18n) ?></h2>
            <div class="dashboard-subscriptions-container">
                <div class="dashboard-subscriptions-list">
                    <div class="subscription-item thin">
                        <p class="subscription-item-title"><?= translate('active_incomes', $i18n) ?></p>
                        <div class="subscription-item-info">
                            <p class="subscription-item-value"><?= ($activeIncomes ?? 0) + ($oneTimeIncomesCount ?? 0) ?></p>
                        </div>
                    </div>

                    <div class="subscription-item thin">
                        <p class="subscription-item-title"><?= translate('monthly_income', $i18n) ?></p>
                        <div class="subscription-item-info">
                            <p class="subscription-item-value income-amount">
                                +<?= CurrencyFormatter::format($totalIncomePerMonth, $currencies[$userData['main_currency']]['code']) ?>
                            </p>
                        </div>
                    </div>

                    <div class="subscription-item thin">
                        <p class="subscription-item-title"><?= translate('yearly_income', $i18n) ?></p>
                        <div class="subscription-item-info">
                            <p class="subscription-item-value income-amount">
                                +<?= CurrencyFormatter::format($totalIncomePerYear, $currencies[$userData['main_currency']]['code']) ?>
                            </p>
                        </div>
                    </div>

                    <div class="subscription-item thin">
                        <p class="subscription-item-title"><?= translate('net_monthly_balance', $i18n) ?></p>
                        <div class="subscription-item-info">
                            <p class="subscription-item-value <?= $netMonthlyBalance >= 0 ? 'balance-positive' : 'balance-negative' ?>">
                                <?= ($netMonthlyBalance >= 0 ? '+' : '-') . CurrencyFormatter::format(abs($netMonthlyBalance), $currencies[$userData['main_currency']]['code']) ?>
                            </p>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    <?php } ?>

    <?php if (isset($inactiveSubscriptions) && $inactiveSubscriptions > 0) { ?>
        <div class="savings-subscriptions">
            <h2><?= translate('your_savings', $i18n) ?></h2>
            <div class="dashboard-subscriptions-container">
                <div class="dashboard-subscriptions-list">
                    <div class="subscription-item thin">
                        <p class="subscription-item-title"><?= translate('inactive_subscriptions', $i18n) ?></p>
                        <div class="subscription-item-info">
                            <p class="subscription-item-value"><?= $inactiveSubscriptions ?></p>
                        </div>
                    </div>

                    <?php if (isset($totalSavingsPerMonth) && $totalSavingsPerMonth > 0) { ?>
                        <div class="subscription-item thin">
                            <p class="subscription-item-title"><?= translate('monthly_savings', $i18n) ?></p>
                            <div class="subscription-item-info">
                                <p class="subscription-item-value">
                                    <?= CurrencyFormatter::format($totalSavingsPerMonth, $currencies[$userData['main_currency']]['code']) ?>
                                </p>
                            </div>
                        </div>

                        <div class="subscription-item thin">
                            <p class="subscription-item-title"><?= translate('yearly_savings', $i18n) ?></p>
                            <div class="subscription-item-info">
                                <p class="subscription-item-value">
                                    <?= CurrencyFormatter::format($totalSavingsPerMonth * 12, $currencies[$userData['main_currency']]['code']) ?>
                                </p>
                            </div>
                        </div>
                    <?php } ?>
                </div>
            </div>
        </div>
    <?php } ?>

</section>

<?php
$query = 'SELECT * FROM subscriptions WHERE user_id = :userId';
$stmt = $db->prepare($query);
$stmt->bindParam(':userId', $userId, SQLITE3_INTEGER);
$result = $stmt->execute();
$subscriptions = [];
while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
    $subscriptions[] = $row;
}
$incomes = [];
if ($db->querySingle("SELECT COUNT(*) FROM sqlite_master WHERE type='table' AND name='incomes'") > 0) {
    $incPopupStmt = $db->prepare('SELECT * FROM incomes WHERE user_id = :userId');
    $incPopupStmt->bindParam(':userId', $userId, SQLITE3_INTEGER);
    $incPopupRes = $incPopupStmt->execute();
    while ($incPopupRes && ($row = $incPopupRes->fetchArray(SQLITE3_ASSOC))) {
        $incomes[] = $row;
    }
}
require_once 'includes/subscription_details_popup.php';
?>

<script src="scripts/dashboard.js?<?= $version ?>"></script>

<?php
require_once 'includes/footer.php';
?>
