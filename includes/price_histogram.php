<?php

// Equal-width bins derived from the account's monthly prices. Scaling every
// price (for example EUR to JPY) preserves the distribution's shape.
function wallos_price_histogram($prices)
{
    $prices = array_values(array_filter($prices, fn($price) => is_numeric($price)
        && is_finite((float) $price) && (float) $price >= 0));
    if ($prices === []) {
        return [];
    }
    $minimum = (float) min($prices);
    $maximum = (float) max($prices);
    if ($minimum === $maximum) {
        return [['label' => (string) $minimum, 'y' => count($prices)]];
    }
    $count = min(20, (int) ceil(log(count($prices), 2) + 1));
    $width = ($maximum - $minimum) / $count;
    $counts = array_fill(0, $count, 0);
    foreach ($prices as $price) {
        $index = min($count - 1, max(0, (int) floor(((float) $price - $minimum) / $width)));
        $counts[$index]++;
    }
    $precision = max(0, min(10, (int) ceil(-log10($width)) + 2));
    $format = function ($value) use ($precision) {
        $label = number_format($value, $precision, '.', '');
        return $precision > 0 ? rtrim(rtrim($label, '0'), '.') : $label;
    };
    $buckets = [];
    for ($i = 0; $i < $count; $i++) {
        $lower = $minimum + $i * $width;
        $upper = $i === $count - 1 ? $maximum : $minimum + ($i + 1) * $width;
        $buckets[] = ['label' => $format($lower) . '–' . $format($upper), 'y' => $counts[$i]];
    }
    return $buckets;
}
