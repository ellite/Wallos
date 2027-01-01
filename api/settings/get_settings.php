<?php
/*
This API Endpoint accepts both POST and GET requests.
It receives the following parameters:
- api_key: the API key of the user.

It returns a JSON object with the following properties:
- success: whether the request was successful (boolean).
- title: the title of the response (string).
- settings: an object containing the user settings.
- notes: warning messages or additional information (array).

Example response:
{
  "success": true,
  "title": "settings",
  "settings": {
    "dark_theme": 0,
    "monthly_price": 1,
    "convert_currency": 1,
    "remove_background": 1,
    "color_theme": "red",
    "hide_disabled": 0,
    "disabled_to_bottom": 1,
    "show_original_price": 0,
    "convert_dashboard_prices": 0,
    "mobile_nav": 1,
    "show_subscription_progress": 0,
    "week_starts_sunday": 0,
    "upcoming_payments_limit": 3,
    "square_icons": 0,
    "custom_colors": {
      "main_color": "#0000ff",
      "accent_color": "#00ffff",
      "hover_color": "#00008b"
    },
    "custom_css": {
      "css": "body { background: #000; }"
    }
  },
  "notes": []
}
*/

require_once '../../includes/connect_endpoint.php';
require_once '../../includes/dashboard_widget_layout.php';
require_once '../../includes/api_helpers.php';

header('Content-Type: application/json; charset=UTF-8');

if ($_SERVER["REQUEST_METHOD"] === "POST" || $_SERVER["REQUEST_METHOD"] === "GET") {
    // if the parameters are not set, return an error

    $apiKey = wallos_api_key_from_headers() ?? $_REQUEST['api_key'] ?? $_REQUEST['apiKey'] ?? null;

    if (!$apiKey) {
        $response = [
            "success" => false,
            "title" => "Missing parameters"
        ];
        echo json_encode($response);
        exit;
    }


    // Get user from API key
    $sql = "SELECT * FROM user WHERE api_key = :apiKey";
    $stmt = $db->prepare($sql);
    $stmt->bindValue(':apiKey', $apiKey);
    $result = $stmt->execute();
    $user = $result->fetchArray(SQLITE3_ASSOC);

    // If the user is not found, return an error
    if (!$user) {
        $response = [
            "success" => false,
            "title" => "Invalid API key"
        ];
        echo json_encode($response);
        exit;
    }

    $userId = $user['id'];

    $sql = "SELECT * FROM settings WHERE user_id = :userId";
    $stmt = $db->prepare($sql);
    $stmt->bindValue(':userId', $userId);
    $result = $stmt->execute();
    $settings = $result->fetchArray(SQLITE3_ASSOC);

    if ($settings) {
        // Null until the account has saved a dashboard order of its own
        $layout = $settings['dashboard_widget_layout'] ?? null;
        unset($settings['user_id'], $settings['dashboard_widget_layout']);
        $settings['dashboard_widgets'] = null;
        if ($layout !== null) {
            foreach (dashboard_widget_layout($layout) as $widgetId => $enabled) {
                $settings['dashboard_widgets'][] = ['widget_id' => $widgetId, 'enabled' => $enabled];
            }
        }
    }

    $sql = "SELECT * FROM custom_colors WHERE user_id = :userId";
    $stmt = $db->prepare($sql);
    $stmt->bindValue(':userId', $userId);
    $result = $stmt->execute();
    $custom_colors = $result->fetchArray(SQLITE3_ASSOC);
    if ($custom_colors) {
        unset($custom_colors['user_id']);
        $settings['custom_colors'] = $custom_colors;
    }
    

    $sql = "SELECT * FROM custom_css_style WHERE user_id = :userId";
    $stmt = $db->prepare($sql);
    $stmt->bindValue(':userId', $userId);
    $result = $stmt->execute();
    $custom_css = $result->fetchArray(SQLITE3_ASSOC);
    if ($custom_css) {
        unset($custom_css['user_id']);
        $settings['custom_css'] = $custom_css;
    }

    $response = [
        "success" => true,
        "title" => "settings",
        "settings" => $settings,
        "notes" => []
    ];

    echo json_encode($response);

    $db->close();

} else {
    $response = [
        "success" => false,
        "title" => "Invalid request method"
    ];
    echo json_encode($response);
    exit;
}

?>
