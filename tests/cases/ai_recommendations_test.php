<?php
require_once WALLOS_ROOT . '/includes/ai_recommendations.php';

wallos_test('AI recommendations describe one-time purchases as lifetime', function () {
    assert_same('One-time purchase (lifetime)', ai_describe_frequency(5, 1), 'one-time cycle');
    assert_same('One-time purchase (lifetime)', ai_describe_frequency('5', 1), 'one-time cycle from database string');
    assert_same('Every month', ai_describe_frequency(3, 1), 'monthly cycle');
    assert_same('Every 2 years', ai_describe_frequency(4, 2), 'yearly cycle with frequency');
    assert_same('Every week', ai_describe_frequency('2', '1'), 'weekly cycle from database strings');
});

wallos_test('AI recommendations prompt protects one-time purchases', function () {
    $prompt = ai_recommendations_prompt([
        ['name' => 'Lifetime Editor', 'price' => '49 EUR', 'frequency' => ai_describe_frequency(5, 1), 'category' => 'Software', 'payer' => 'Alex'],
        ['name' => 'Streaming', 'price' => '10 EUR', 'frequency' => ai_describe_frequency(3, 1), 'category' => 'Entertainment', 'payer' => 'Alex'],
    ], 'English');
    assert_contains('"frequency": "One-time purchase (lifetime)"', $prompt, 'one-time purchase is marked as lifetime');
    assert_not_contains('Every unit', $prompt, 'one-time purchase is not described as recurring');
    assert_contains('Do NOT suggest cancelling or changing one-time purchases', $prompt, 'prompt forbids cancelling lifetime purchases');
    assert_contains('perpetual licenses already paid for', $prompt, 'prompt explains lifetime purchases are already paid');
});

wallos_test('on-demand and scheduled AI recommendations share the prompt builder', function () {
    foreach (['endpoints/ai/generate_recommendations.php', 'endpoints/cronjobs/generaterecommendations.php'] as $file) {
        $source = file_get_contents(WALLOS_ROOT . '/' . $file);
        assert_contains('ai_recommendations.php', $source, $file . ' loads the shared helper');
        assert_contains('ai_describe_frequency(', $source, $file . ' uses the shared frequency description');
        assert_contains('ai_recommendations_prompt(', $source, $file . ' uses the shared prompt');
        assert_not_contains('function describeFrequency(', $source, $file . ' has no local frequency description to drift');
    }
});
