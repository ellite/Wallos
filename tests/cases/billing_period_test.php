<?php
require_once WALLOS_ROOT . '/includes/payment_schedule.php';

wallos_test('the billing period follows the calendar and the billing day, not 30-day months', function () {
    $period = fn($next, $cycle, $frequency, $anchor, $today) => array_map(
        fn($date) => $date->format('Y-m-d'),
        wallos_billing_period($next, $cycle, $frequency, $anchor, new DateTime($today))
    );
    assert_same(['2027-01-31', '2027-02-28'], $period('2027-02-28', 3, 1, '2027-01-31', '2027-02-10'), 'short month');
    assert_same(['2027-02-28', '2027-03-31'], $period('2027-03-31', 3, 1, '2027-01-31', '2027-03-01'), 'back on the 31st');
    assert_same(['2027-01-15', '2027-02-15'], $period('2027-04-15', 3, 1, null, '2027-01-20'), 'several periods ahead');
    assert_same(['2027-01-01', '2027-02-01'], $period('2027-02-01', 3, 1, null, '2027-03-05'), 'overdue keeps the missed period');
    assert_same(['2028-02-29', '2029-02-28'], $period('2029-02-28', 4, 1, '2028-02-29', '2028-06-01'), 'leap year');
    assert_same(null, wallos_billing_period('2027-02-01', 5, 1, null, new DateTime()), 'one-time has none');
});

wallos_test('a payment made at the start of a 31-day period still counts at its end', function () {
    $next = (new DateTime('today'))->modify('+1 day');
    $paid = wallos_add_months($next, -1, (int) $next->format('j'))->format('Y-m-d');
    assert_true(isPaidThisCycle($paid, 3, 1, $next->format('Y-m-d')), 'first day of the period counts');
    $before = (new DateTime($paid))->modify('-1 day')->format('Y-m-d');
    assert_true(!isPaidThisCycle($before, 3, 1, $next->format('Y-m-d')), 'the day before does not');
    assert_true(getSubscriptionProgress(3, 1, $next->format('Y-m-d')) >= 96, 'nearly complete the day before payment');
    assert_equals(100, getSubscriptionProgress(3, 1, date('Y-m-d')), 'complete on the payment day');
});
