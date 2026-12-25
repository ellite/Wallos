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

/** Total the remaining recurring payments through the last day of the calendar month. */
function get_calendar_month_renewal_total(array $subscriptions, DateTime $referenceDate, SQLite3 $db, $userId): float
{
    $today = createDateAtMidnight($referenceDate);
    $monthEnd = (clone $today)->modify('last day of this month');
    $total = 0.0;

    foreach ($subscriptions as $subscription) {
        $cycle = (int) $subscription['cycle'];
        $nextPayment = trim($subscription['next_payment'] ?? '');
        if ((int) $subscription['inactive'] !== 0 || $cycle === 5 || !wallos_valid_payment_date($nextPayment)) {
            continue;
        }

        // The calendar can reconstruct past occurrences. A forecast starts at the recorded next payment.
        $next = DateTime::createFromFormat('!Y-m-d', $nextPayment, $today->getTimezone());
        $occurrences = getSubscriptionOccurrencesInRange($subscription, max($today, $next), $monthEnd);
        if ($occurrences === []) {
            continue;
        }

        $count = count($occurrences);
        if ($occurrences[0]->format('Y-m-d') === $nextPayment
            && isPaidThisCycle($subscription['paid_at'] ?? null, $cycle, $subscription['frequency'], $nextPayment, $subscription['anchor_date'] ?? null, $today)) {
            $count--;
        }

        $total += $count * wallos_convert_price($subscription['price'], $subscription['currency_id'], $db, $userId);
    }

    return $total;
}
