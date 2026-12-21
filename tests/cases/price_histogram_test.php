<?php
require_once WALLOS_ROOT . '/includes/price_histogram.php';
wallos_test('price histogram scales with the currency rather than a fixed USD grid (#1242)', function () {
    $prices = [3, 5, 10, 20, 50];
    $small = wallos_price_histogram($prices);
    $large = wallos_price_histogram(array_map(fn($value) => $value * 100, $prices));
    assert_same(array_column($small, 'y'), array_column($large, 'y'), 'same shape in a larger nominal currency');
    assert_same(5, array_sum(array_column($large, 'y')), 'every subscription counted once');
    assert_same(4, count($large), 'Sturges bin count');
    assert_true(count(array_filter(array_column($large, 'y'))) > 1, 'large currency is not collapsed into one bucket');
    assert_same('300–1475', $large[0]['label'], 'boundaries reflect actual prices');
});
wallos_test('price histogram handles empty and identical prices', function () {
    assert_same([], wallos_price_histogram([]), 'empty data');
    assert_same([['label'=>'0', 'y'=>3]], wallos_price_histogram([0,0,0]), 'free subscriptions');
    assert_same([['label'=>'1500', 'y'=>4]], wallos_price_histogram([1500,1500,1500,1500]), 'constant prices need just one bin');
});
wallos_test('price histogram counts endpoints, small values and outliers without losing entries', function () {
    foreach ([[0, 1, 2, 3, 4], [0.000001, 0.000002, 0.000005], [1, 2, 3, 1000000]] as $prices) {
        $bins = wallos_price_histogram($prices);
        assert_same(count($prices), array_sum(array_column($bins, 'y')), 'all prices counted, including maximum');
        assert_same(count($bins), count(array_unique(array_column($bins, 'label'))), 'labels stay distinct');
    }
    assert_same([['label'=>'2', 'y'=>1]], wallos_price_histogram([null, 'bad', -1, INF, NAN, 2]), 'invalid values omitted');
});

wallos_test('the cost projection starts at midnight, so payments due on the 1st are counted', function () {
    $source = file_get_contents(WALLOS_ROOT . '/includes/stats_extra_calculations.php');
    assert_true(strpos($source, "new DateTime('first day of next month midnight')") !== false, 'no time of day');
});
