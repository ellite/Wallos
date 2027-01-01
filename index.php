<?php

require_once 'includes/header.php';
require_once 'includes/getdbkeys.php';
require_once 'includes/logo_theme_variant.php';
require_once 'includes/html_text.php';
require_once 'includes/upcoming_payments.php';
require_once 'includes/upcoming_cancellations.php';
require_once 'includes/dashboard_widget_layout.php';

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

function formatDashboardPrice($subscription, $mainCurrencyId, $settings, $currencies, $db, $userId)
{
    $originalPrice = formatPrice($subscription['price'], $currencies[$subscription['currency_id']]['code'], $currencies);
    $convertedPrice = get_converted_dashboard_price($subscription, $mainCurrencyId, $settings, $db, $userId);

    if ($convertedPrice === null) {
        return $originalPrice;
    }

    $displayPrice = formatPrice($convertedPrice, $currencies[$mainCurrencyId]['code'], $currencies);
    if ($settings['showOriginalPrice'] === 'true') {
        $displayPrice .= ' <span class="original_price">(' . $originalPrice . ')</span>';
    }

    return $displayPrice;
}

function formatDate($date, $lang = 'en')
{
    $currentYear = date('Y');
    $dateYear = date('Y', strtotime($date));

    // Determine the date format based on whether the year matches the current year
    $dateFormat = ($currentYear == $dateYear) ? 'MMM d' : 'MMM yyyy';

    // Try to create an IntlDateFormatter; if it fails, fallback to 'en'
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
        $lang = 'en'; // Fallback to English on error
        $formatter = new IntlDateFormatter(
            $lang,
            IntlDateFormatter::SHORT,
            IntlDateFormatter::NONE,
            null,
            null,
            $dateFormat
        );
    }

    // Format the date
    $formattedDate = $formatter->format(new DateTime($date));

    return $formattedDate;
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
$stmt = $db->prepare("SELECT id, logo, logo_text_color, logo_variant, name, price, currency_id, next_payment, inactive, auto_renew, cycle, frequency, paid_at, anchor_date FROM subscriptions WHERE user_id = :userId AND next_payment < date('now') AND auto_renew = 0 AND inactive = 0 AND cycle != 5 ORDER BY next_payment ASC");
$stmt->bindValue(':userId', $userId, SQLITE3_INTEGER);
$result = $stmt->execute();
$overdueSubscriptions = [];
while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
    if (!isPaidThisCycle($row['paid_at'] ?? null, $row['cycle'], $row['frequency'], $row['next_payment'], $row['anchor_date'])) {
        $overdueSubscriptions[] = $row;
    }
}
$hasOverdueSubscriptions = !empty($overdueSubscriptions);

// Fetch the subscriptions whose cancellation reminder is still ahead (shared with
// the statistics page, so both stay in step).
$upcomingCancellations = get_upcoming_cancellations($db, $userId);
$hasUpcomingCancellations = !empty($upcomingCancellations);

require_once 'includes/stats_calculations.php';

$monthEndRenewals = get_calendar_month_renewal_total($subscriptions, $today, $db, $userId);

// Get AI Recommendations for user
$stmt = $db->prepare("SELECT * FROM ai_recommendations WHERE user_id = :userId");
$stmt->bindValue(':userId', $userId, SQLITE3_INTEGER);
$result = $stmt->execute();
$aiRecommendations = [];
while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
    $aiRecommendations[] = $row;
}

$dashboardWidgets = dashboard_widget_layout($settings['dashboard_widget_layout'] ?? null);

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
    <div class="dashboard-heading">
        <h1><?= translate('hello', $i18n) ?> <?= htmlSafe($first_name) ?></h1>
        <button type="button" class="image-button" id="edit-dashboard-widgets"
                title="<?= htmlSafe(translate('edit_dashboard_widgets', $i18n)) ?>"
                aria-label="<?= htmlSafe(translate('edit_dashboard_widgets', $i18n)) ?>"
                aria-controls="dashboard-widget-editor" aria-expanded="false" hidden>
            <i class="fa-solid fa-pen-to-square" aria-hidden="true"></i>
        </button>
    </div>
    <form id="dashboard-widget-editor" aria-labelledby="edit-dashboard-widgets"
          data-save-error="<?= htmlSafe(translate('dashboard_widget_save_failed', $i18n)) ?>" hidden>
        <fieldset>
            <p><?= htmlSafe(translate('dashboard_widget_editor_help', $i18n)) ?></p>
            <ul class="dashboard-widget-list sortable-list">
                <?php foreach ($dashboardWidgets as $widgetId => $enabled) {
                    $titleKey = $widgetId === 'period_budget' && !(isset($periodBudget) && $periodBudget > 0)
                        ? 'payment_period' : DASHBOARD_WIDGET_TITLES[$widgetId];
                    $title = translate($titleKey, $i18n);
                    if ($widgetId === 'upcoming') {
                        $title .= ' / ' . translate('upcoming_cancellations', $i18n);
                    }
                    ?>
                    <li data-widget-id="<?= $widgetId ?>">
                        <span class="drag-icon" aria-hidden="true" hidden><i class="fa-solid fa-grip-vertical"></i></span>
                        <label class="dashboard-widget-title" for="dashboard-widget-<?= $widgetId ?>"><?= htmlSafe($title) ?></label>
                        <div class="dashboard-widget-visibility">
                            <input type="checkbox" id="dashboard-widget-<?= $widgetId ?>" <?= $enabled ? 'checked' : '' ?>>
                            <label for="dashboard-widget-<?= $widgetId ?>"></label>
                        </div>
                        <button type="button" class="image-button" data-move="up"
                                aria-label="<?= htmlSafe(sprintf(translate('move_dashboard_widget_up', $i18n), $title)) ?>">
                            <i class="fa-solid fa-arrow-up" aria-hidden="true"></i>
                        </button>
                        <button type="button" class="image-button" data-move="down"
                                aria-label="<?= htmlSafe(sprintf(translate('move_dashboard_widget_down', $i18n), $title)) ?>">
                            <i class="fa-solid fa-arrow-down" aria-hidden="true"></i>
                        </button>
                    </li>
                <?php } ?>
            </ul>
            <span class="sr-only" role="status"
                  data-announcement="<?= htmlSafe(translate('dashboard_widget_position', $i18n)) ?>"></span>
            <div class="dashboard-widget-actions">
                <button type="button" class="button secondary-button" data-cancel><?= htmlSafe(translate('cancel', $i18n)) ?></button>
                <button type="submit" class="button"><?= htmlSafe(translate('save', $i18n)) ?></button>
            </div>
        </fieldset>
    </form>

    <?php foreach ($dashboardWidgets as $widgetId => $enabled) {
        if (!$enabled) {
            continue;
        }

    ?>

    <?php
    // If there are overdue subscriptions, display them
    if ($widgetId === 'overdue' && $hasOverdueSubscriptions) {
        ?>
        <div class="overdue-subscriptions">
            <h2><?= translate('overdue_renewals', $i18n) ?></h2>
            <div class="dashboard-subscriptions-container">
                <div class="dashboard-subscriptions-list">
                    <?php

                    foreach ($overdueSubscriptions as $subscription) {
                        $subscriptionName = htmlSafe($subscription['name']);
                        $subscriptionNextPayment = $subscription['next_payment'];
                        $subscriptionDisplayNextPayment = formatDate($subscriptionNextPayment, $lang);
                        $subscriptionDisplayPrice = formatDashboardPrice($subscription, $userData['main_currency'], $settings, $currencies, $db, $userId);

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
                                <p class="subscription-item-date"> <?= $subscriptionDisplayNextPayment ?>
                                </p>
                                <p class="subscription-item-price"> <?= $subscriptionDisplayPrice ?></p>
                            </div>
                        </div>
                        <?php
                    }
                    ?>
                </div>
            </div>
        </div>
        <?php
    }
    ?>

    <?php if ($widgetId === 'upcoming') { ?>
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
                        $subscriptionNextPayment = $subscription['next_payment'];
                        $subscriptionDisplayNextPayment = formatDate($subscriptionNextPayment, $lang);
                        $subscriptionDisplayPrice = formatDashboardPrice($subscription, $userData['main_currency'], $settings, $currencies, $db, $userId);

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
                                <p class="subscription-item-price"> <?= $subscriptionDisplayPrice ?></p>
                            </div>
                        </div>
                        <?php
                    }
                }
                ?>
            </div>
        </div>

        <?php if ($hasUpcomingCancellations) { ?>
            <div class="cancellation-subscriptions">
                <h2><?= translate('upcoming_cancellations', $i18n) ?></h2>
                <div class="dashboard-subscriptions-container">
                    <div class="dashboard-subscriptions-list">
                        <?php
                        foreach ($upcomingCancellations as $subscription) {
                            $subscriptionName = htmlSafe($subscription['name']);
                            $subscriptionDisplayCancellationDate = formatDate($subscription['cancellation_date'], $lang);
                            $subscriptionDisplayPrice = formatDashboardPrice($subscription, $userData['main_currency'], $settings, $currencies, $db, $userId);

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
                                    <p class="subscription-item-price"> <?= $subscriptionDisplayPrice ?></p>
                                </div>
                            </div>
                            <?php
                        }
                        ?>
                    </div>
                </div>
            </div>
        <?php } ?>
    </div>

    <?php } ?>

        <?php if ($widgetId === 'ai' && !empty($aiRecommendations)) { ?>
            <div class="ai-recommendations">
                <h2><?= translate('ai_recommendations', $i18n) ?></h2>
                <div class="ai-recommendations-container">
                    <ul class="ai-recommendations-list">
                        <?php

                        foreach ($aiRecommendations as $key => $recommendation) { ?>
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

        <?php if ($widgetId === 'monthly_budget' && isset($totalCostPerMonth)) { ?>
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
                        <div class="subscription-item thin">
                            <p class="subscription-item-title"><?= translate('amount_due', $i18n) ?></p>
                            <div class="subscription-item-info">
                                <p class="subscription-item-value">
                                    <?= CurrencyFormatter::format($monthEndRenewals, $currencies[$userData['main_currency']]['code']) ?>
                                </p>
                            </div>
                        </div>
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
        // The period block is about the period, not about the budget: a user who
        // aligns the period to their payslip wants to see what is left to pay
        // whether or not they also set an amount to compare it against. The
        // second arm keeps the block for anyone who had a period budget before
        // the opt-in existed.
        if ($widgetId === 'period_budget' && ($periodScopesStatistics || (isset($periodBudget) && $periodBudget > 0))) { ?>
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
                    </div>
                </div>
            </div>
        <?php } ?>

    <?php if ($widgetId === 'subscriptions' && isset($activeSubscriptions) && $activeSubscriptions > 0) { ?>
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

    <?php if ($widgetId === 'savings' && isset($inactiveSubscriptions) && $inactiveSubscriptions > 0) { ?>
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
    <?php } ?>

</section>

<?php
// Get all subscriptions for user details lookup
$query = 'SELECT * FROM subscriptions WHERE user_id = :userId';
$stmt = $db->prepare($query);
$stmt->bindParam(':userId', $userId, SQLITE3_INTEGER);
$result = $stmt->execute();
$subscriptions = [];
while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
    $subscriptions[] = $row;
}
require_once 'includes/subscription_details_popup.php';
?>

<script src="scripts/libs/sortable.min.js"></script>
<script src="scripts/dashboard.js?<?= $version ?>"></script>

<?php
require_once 'includes/footer.php';
?>
