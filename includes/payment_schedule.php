<?php
require_once __DIR__ . '/inputvalidation.php';

/*
  Monthly and yearly schedules remember the day they are billed on in
  subscriptions.anchor_date. A month too short for that day uses its last day,
  and the following months go back to it: 31 Jan, 28 Feb, 31 Mar.
*/

/*
  Free trials. subscriptions.trial_end_date is the day the trial turns into a
  paid subscription: nothing is paid before it, the normal price from it on. The
  price is stored from the start, so nothing has to change on that day.

  The next payment is never before the trial end, see wallos_valid_trial_end(),
  so it is always a payment of the full price.
*/

/** Whether a subscription is still free on a date (YYYY-MM-DD), by default today. */
function wallos_in_trial(array $subscription, $date = null)
{
    $trialEnd = $subscription['trial_end_date'] ?? null;

    return wallos_valid_payment_date($trialEnd) && ($date ?? date('Y-m-d')) < $trialEnd;
}

/** A trial end has to be a date, and the first payment cannot come before it. */
function wallos_valid_trial_end($trialEnd, $nextPayment)
{
    return wallos_valid_payment_date($trialEnd) && $trialEnd <= $nextPayment;
}

/**
 * The date to remind about. Up to and including the day a trial ends that is the
 * trial end, in place of the payment it leads to, so there is one reminder.
 *
 * @return array [date, whether it is the end of a trial]
 */
function wallos_reminder_date(array $subscription, $today)
{
    $trialEnd = $subscription['trial_end_date'] ?? null;

    return wallos_valid_payment_date($trialEnd) && $today <= $trialEnd
        ? [$trialEnd, true]
        : [$subscription['next_payment'], false];
}

/** Moves a date by whole months onto the given day, clamped to the month's length. */
function wallos_add_months(DateTimeInterface $date, $months, $day)
{
    $result = DateTime::createFromInterface($date);
    $result->setDate((int) $result->format('Y'), (int) $result->format('n') + (int) $months, 1);
    $result->setDate((int) $result->format('Y'), (int) $result->format('n'), min((int) $day, (int) $result->format('t')));

    return $result;
}

/**
 * The billing day for a schedule. The anchor is only believed while the next
 * payment agrees with it, so a date changed by other means wins over a stale one.
 */
function wallos_anchor_day($anchorDate, DateTimeInterface $nextPayment)
{
    $day = (int) $nextPayment->format('j');
    if (!wallos_valid_payment_date($anchorDate)) {
        return $day;
    }
    $anchorDay = (int) substr($anchorDate, 8, 2);

    return min($anchorDay, (int) $nextPayment->format('t')) === $day ? $anchorDay : $day;
}

/** The anchor date to keep when a schedule moves on from this next payment. */
function wallos_current_anchor($anchorDate, $nextPayment)
{
    $day = (int) substr($nextPayment, 8, 2);

    return wallos_anchor_day($anchorDate, new DateTime($nextPayment)) === $day ? $nextPayment : $anchorDate;
}

/**
 * The anchor for a newly entered next payment date. That is the date itself,
 * unless it is a month end standing in for the later day the subscription
 * started on (started 31 Jan, next payment 28 Feb).
 */
function wallos_anchor_date($startDate, $nextPayment, $cycle, $frequency)
{
    if (!in_array((int) $cycle, [3, 4], true)
        || !wallos_valid_payment_date($startDate) || !wallos_valid_payment_date($nextPayment)
        || $startDate >= $nextPayment) {
        return $nextPayment;
    }

    $start = new DateTime($startDate);
    $next = new DateTime($nextPayment);
    $months = ((int) $next->format('Y') - (int) $start->format('Y')) * 12
        + (int) $next->format('n') - (int) $start->format('n');
    $step = max(1, (int) $frequency) * ((int) $cycle === 4 ? 12 : 1);
    $onSchedule = $months % $step === 0
        && wallos_add_months($start, $months, (int) $start->format('j'))->format('Y-m-d') === $nextPayment;

    return $onSchedule ? $startDate : $nextPayment;
}

/** Records the anchor after a save, unless the next payment date was left as it was. */
function wallos_save_anchor_date($db, $subscriptionId, $previousNextPayment, $startDate)
{
    $stmt = $db->prepare('SELECT next_payment, cycle, frequency FROM subscriptions WHERE id = :id');
    $stmt->bindValue(':id', $subscriptionId, SQLITE3_INTEGER);
    $row = $stmt->execute()->fetchArray(SQLITE3_ASSOC);
    if (!$row || $row['next_payment'] === $previousNextPayment) {
        return;
    }

    $stmt = $db->prepare('UPDATE subscriptions SET anchor_date = :anchor WHERE id = :id');
    $stmt->bindValue(':anchor', wallos_anchor_date($startDate, $row['next_payment'], $row['cycle'], $row['frequency']), SQLITE3_TEXT);
    $stmt->bindValue(':id', $subscriptionId, SQLITE3_INTEGER);
    $stmt->execute();
}

/** The next payment date moved by a number of billing cycles, negative for earlier ones. */
function wallos_shift_cycles(DateTimeInterface $nextPayment, $cycles, $cycle, $frequency, $anchorDate = null)
{
    $step = (int) $cycles * (int) $frequency;
    if ((int) $cycle === 3 || (int) $cycle === 4) {
        return wallos_add_months($nextPayment, $step * ((int) $cycle === 4 ? 12 : 1), wallos_anchor_day($anchorDate, $nextPayment));
    }

    return DateTime::createFromInterface($nextPayment)->modify(($step * ((int) $cycle === 2 ? 7 : 1)) . ' days');
}

/** Whether a date, as YYYY-MM-DD, comes before the day the subscription started. */
function wallos_before_start(array $subscription, $date)
{
    $start = trim($subscription['start_date'] ?? '');

    return wallos_valid_payment_date($start) && $date < $start;
}

/**
 * The billing period measured against today: the one containing it, or the one
 * that ended on the next payment date when that is already past.
 *
 * @return DateTime[]|null [start, end], null for one-time or unusable schedules
 */
function wallos_billing_period($nextPayment, $cycle, $frequency, $anchorDate, DateTime $today)
{
    if (!validate_frequency((int) $cycle, 1, 4) || (int) $frequency < 1 || !wallos_valid_payment_date($nextPayment)) {
        return null;
    }
    $next = new DateTime($nextPayment);
    $back = 1;
    // Bounded: a date absurdly far ahead stops at the earliest period reached.
    while ($today <= $next && $back < 10000 && wallos_shift_cycles($next, -$back, $cycle, $frequency, $anchorDate) > $today) {
        $back++;
    }

    return [
        wallos_shift_cycles($next, -$back, $cycle, $frequency, $anchorDate),
        wallos_shift_cycles($next, 1 - $back, $cycle, $frequency, $anchorDate),
    ];
}

function isPaidThisCycle($paidAt, $cycle, $frequency, $nextPayment, $anchorDate = null, ?DateTime $today = null)
{
    $today ??= new DateTime('today');
    $period = $paidAt ? wallos_billing_period($nextPayment, $cycle, $frequency, $anchorDate, $today) : null;
    if ($period === null) {
        return false;
    }
    $paidDate = new DateTime($paidAt);
    $next = new DateTime($nextPayment);

    if ($today > $next) {
        // Overdue: the window runs forward from the missed payment.
        return $paidDate >= $next && $paidDate <= wallos_shift_cycles($next, 1, $cycle, $frequency, $anchorDate);
    }

    return $paidDate >= $period[0] && $paidDate <= $next;
}

/** Percentage of the current billing period that has passed, above 100 when overdue. */
function getSubscriptionProgress($cycle, $frequency, $next_payment, $anchorDate = null)
{
    $today = new DateTime('today');
    $period = wallos_billing_period($next_payment, $cycle, $frequency, $anchorDate, $today);
    if ($period === null) {
        return 0;
    }
    [$start, $end] = $period;

    return floor($start->diff($today)->days / max(1, $start->diff($end)->days) * 100);
}

/** Fail closed before constructing an interval, and bound all catch-up work. */
function wallos_advance_payment($date, $frequency, $cycle, DateTime $currentDate, $renew = false, $anchorDate = null)
{
    $units = [1 => 'D', 2 => 'W', 3 => 'M', 4 => 'Y'];
    if (!validate_frequency($frequency) || !validate_frequency($cycle, 1, 4)
        || !wallos_valid_payment_date($date)) {
        throw new InvalidArgumentException('Invalid subscription payment schedule');
    }
    $next = new DateTime($date);
    $original = clone $next;
    $interval = new DateInterval('P' . (int)$frequency . $units[(int)$cycle]);
    $months = [3 => 1, 4 => 12][(int)$cycle] ?? 0;
    $anchorDay = wallos_anchor_day($anchorDate, $original);
    $safety = 0;
    while ($next < $currentDate || ($renew && $next == $original)) {
        if (++$safety > 10000) {
            throw new RuntimeException('Payment schedule iteration limit exceeded');
        }
        $previous = clone $next;
        if ($months > 0) {
            // Counted from the original date, so a short month does not carry over.
            $next = wallos_add_months($original, $safety * $months * (int)$frequency, $anchorDay);
        } else {
            $next->add($interval);
        }
        if ($next <= $previous) {
            throw new RuntimeException('Payment schedule did not advance');
        }
    }
    return $next;
}
