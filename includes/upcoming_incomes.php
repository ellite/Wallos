<?php

require_once __DIR__ . '/upcoming_payments.php';

if (!function_exists('isIncomeReceived')) {
    /**
     * Determines whether an income entry has been received for its current cycle
     * (or, for one-time income, whether it has been received / auto-credited).
     */
    function isIncomeReceived($paidAt, $cycle, $frequency, $nextPayment, $autoRenew = 1)
    {
        $cycle = (int) $cycle;
        if ($cycle === 5) {
            if (!empty($paidAt)) {
                return true;
            }
            if ((int) $autoRenew === 1 && !empty($nextPayment)) {
                $today = (new DateTime('now'))->format('Y-m-d');
                return trim($nextPayment) <= $today;
            }
            return false;
        }

        return isPaidThisCycle($paidAt, $cycle, (int) $frequency, $nextPayment);
    }
}

/**
 * Fetch upcoming expected incomes shown on the dashboard (both recurring and
 * unreceived one-time entries due today or later).
 *
 * @param SQLite3 $db
 * @param int     $userId
 * @param mixed   $limit
 * @return array
 */
function get_upcoming_incomes($db, $userId, $limit)
{
    $limit = normalize_upcoming_payments_limit($limit);

    $stmt = $db->prepare("SELECT id, logo, logo_text_color, logo_variant, name, price, currency_id, next_payment, inactive, auto_renew, cycle, frequency, paid_at
        FROM incomes
        WHERE user_id = :userId
          AND next_payment >= date('now')
          AND inactive = 0
        ORDER BY next_payment ASC");
    $stmt->bindValue(':userId', $userId, SQLITE3_INTEGER);
    $result = $stmt->execute();

    $incomes = [];
    while ($result && ($row = $result->fetchArray(SQLITE3_ASSOC))) {
        if (isIncomeReceived($row['paid_at'] ?? null, $row['cycle'], $row['frequency'], $row['next_payment'], $row['auto_renew'] ?? 1)) {
            continue;
        }
        $incomes[] = $row;
        if (count($incomes) >= $limit) {
            break;
        }
    }

    return $incomes;
}

/**
 * Fetch manual incomes whose expected date has passed without confirmation.
 * Includes both recurring manual incomes and unconfirmed manual one-time incomes.
 *
 * @param SQLite3 $db
 * @param int     $userId
 * @return array
 */
function get_overdue_incomes($db, $userId)
{
    $stmt = $db->prepare("SELECT id, logo, logo_text_color, logo_variant, name, price, currency_id, next_payment, inactive, auto_renew, cycle, frequency, paid_at
        FROM incomes
        WHERE user_id = :userId
          AND next_payment < date('now')
          AND auto_renew = 0
          AND inactive = 0
        ORDER BY next_payment ASC");
    $stmt->bindValue(':userId', $userId, SQLITE3_INTEGER);
    $result = $stmt->execute();

    $overdue = [];
    while ($result && ($row = $result->fetchArray(SQLITE3_ASSOC))) {
        if (!isIncomeReceived($row['paid_at'] ?? null, $row['cycle'], $row['frequency'], $row['next_payment'], $row['auto_renew'] ?? 0)) {
            $overdue[] = $row;
        }
    }

    return $overdue;
}

?>
