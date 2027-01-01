<?php

const DASHBOARD_WIDGET_TITLES = [
    'overdue' => 'overdue_renewals',
    'upcoming' => 'upcoming_payments_and_cancellations',
    'ai' => 'ai_recommendations',
    'monthly_budget' => 'monthly_budget',
    'period_budget' => 'period_budget',
    'subscriptions' => 'your_subscriptions',
    'savings' => 'your_savings',
];

// Keep the first valid preference for each known widget, in saved order.
function dashboard_widget_choices($widgets): array
{
    $choices = [];
    if (is_array($widgets)) {
        foreach ($widgets as $widget) {
            $id = $widget->widget_id ?? null;
            $enabled = $widget->enabled ?? null;
            if (is_string($id) && isset(DASHBOARD_WIDGET_TITLES[$id]) && is_bool($enabled) && !isset($choices[$id])) {
                $choices[$id] = $enabled;
            }
        }
    }

    return $choices;
}

function dashboard_widget_layout(?string $savedLayout): array
{
    return dashboard_widget_choices(json_decode($savedLayout ?? ''))
        + array_fill_keys(array_keys(DASHBOARD_WIDGET_TITLES), true);
}

function parse_dashboard_widget_layout($widgets): ?array
{
    $count = count(DASHBOARD_WIDGET_TITLES);
    if (!is_array($widgets) || count($widgets) !== $count) {
        return null;
    }

    $choices = dashboard_widget_choices($widgets);
    if (count($choices) !== $count) {
        return null;
    }

    return array_map(
        fn($id, $enabled) => ['widget_id' => $id, 'enabled' => $enabled],
        array_keys($choices),
        array_values($choices)
    );
}
