<?php
require_once __DIR__ . '/payment_schedule.php';
require_once __DIR__ . '/budget_period_calculations.php';
require_once __DIR__ . '/currency_rates.php';

const UPCOMING_PAYMENTS_LIMITS = [3, 5, 10, 20];

/**
 * Parse a dashboard limit and return null for unsupported values.
 *
 * @param mixed $limit
 * @return int|null
 */
function parse_upcoming_payments_limit($limit)
{
    if (is_string($limit) && ctype_digit($limit)) {
        $limit = (int) $limit;
    }

    return is_int($limit) && in_array($limit, UPCOMING_PAYMENTS_LIMITS, true) ? $limit : null;
}

/**
 * Return a supported dashboard limit, falling back to the current default.
 *
 * @param mixed $limit
 * @return int
 */
function normalize_upcoming_payments_limit($limit)
{
    return parse_upcoming_payments_limit($limit) ?? 3;
}

/**
 * The price of a dashboard card converted to the main currency, or null when the
 * card shows the price as it will be charged, which is the default (#1142).
 *
 * @param array   $subscription
 * @param int     $mainCurrencyId
 * @param array   $settings
 * @param SQLite3 $db
 * @param int     $userId
 * @return float|null
 */
function get_converted_dashboard_price($subscription, $mainCurrencyId, $settings, $db, $userId)
{
    if (($settings['convertCurrency'] ?? 'false') !== 'true'
        || empty($settings['convert_dashboard_prices'])
        || $subscription['currency_id'] == $mainCurrencyId
        || !hasExchangeRate($subscription['currency_id'], $db, $userId)) {
        return null;
    }

    return wallos_convert_price($subscription['price'], $subscription['currency_id'], $db, $userId);
}

/**
 * Fetch the upcoming subscriptions shown on the dashboard.
 *
 * @param SQLite3 $db
 * @param int      $userId
 * @param mixed    $limit
 * @return array
 */
function get_upcoming_payments($db, $userId, $limit)
{
    $limit = normalize_upcoming_payments_limit($limit);

    $stmt = $db->prepare("SELECT id, logo, logo_text_color, logo_variant, name, price, currency_id, next_payment, inactive, cycle, frequency, paid_at, anchor_date
        FROM subscriptions
        WHERE user_id = :userId
          AND next_payment >= date('now')
          AND (final_payment_date IS NULL OR final_payment_date = '' OR next_payment <= final_payment_date)
          AND inactive = 0
          AND cycle != 5
        ORDER BY next_payment ASC");
    $stmt->bindValue(':userId', $userId, SQLITE3_INTEGER);
    $result = $stmt->execute();

    $subscriptions = [];
    while ($result && ($row = $result->fetchArray(SQLITE3_ASSOC))) {
        // Skip subscriptions already marked as paid for the current cycle.
        if (isPaidThisCycle($row['paid_at'] ?? null, $row['cycle'], $row['frequency'], $row['next_payment'], $row['anchor_date'])) {
            continue;
        }
        $subscriptions[] = $row;
        if (count($subscriptions) >= $limit) {
            break;
        }
    }

    return $subscriptions;
}

/** What is still due from the reference date to the end of its calendar month. */
function get_calendar_month_renewal_total(array $subscriptions, DateTime $referenceDate, SQLite3 $db, $userId): float
{
    $today = createDateAtMidnight($referenceDate);

    return computeAmountNeededInPeriod($subscriptions, $today, (clone $today)->modify('last day of this month'), $db, $userId);
}
