<?php
require_once __DIR__ . '/../../includes/http_client.php';

require_once '../../includes/connect_endpoint.php';
require_once '../../includes/validate_endpoint.php';
require_once '../../includes/ssrf_helper.php';

$postData = file_get_contents("php://input");
$data = json_decode($postData, true);

if (
    !isset($data["webhook_url"]) || $data["webhook_url"] == "" ||
    !isset($data["bot_username"]) || $data["bot_username"] == "" ||
    !isset($data["bot_icon_emoji"]) || $data["bot_icon_emoji"] == ""
) {
    $response = [
        "success" => false,
        "message" => translate('fill_mandatory_fields', $i18n)
    ];
    echo json_encode($response);
} else {
    // Set the message parameters
    $title = translate('wallos_notification', $i18n);
    $message = translate('test_notification', $i18n);

    $webhook_url = $data["webhook_url"];
    $bot_username = $data["bot_username"];
    $bot_icon_emoji = $data["bot_icon_emoji"];

    // Validate URL scheme
    $parsedUrl = parse_url($webhook_url);
    if (
        !isset($parsedUrl['scheme']) ||
        !in_array(strtolower($parsedUrl['scheme']), ['http', 'https']) ||
        !filter_var($webhook_url, FILTER_VALIDATE_URL)
    ) {
        die(json_encode([
            "success" => false,
            "message" => translate("error", $i18n)
        ]));
    }

    $ssrf = validate_webhook_url_for_ssrf($webhook_url, $db, $i18n, $userId);

    $postfields = [
        'text' => $message,
    ];

    if (!empty($bot_username)) {
        $postfields['username'] = $bot_username;
    }

    if (!empty($bot_icon_emoji)) {
        $postfields['icon_emoji'] = $bot_icon_emoji;
    }

    $ch = curl_init();

    // Set the URL and other options
    curl_setopt($ch, CURLOPT_URL, $webhook_url);
    curl_setopt($ch, CURLOPT_FOLLOWLOCATION, false); 
    curl_setopt($ch, CURLOPT_RESOLVE, ["{$ssrf['host']}:{$ssrf['port']}:{$ssrf['ip']}"]);
    curl_setopt($ch, CURLOPT_POST, 1);
    curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($postfields));
    curl_setopt($ch, CURLOPT_HTTPHEADER, [
        'Content-Type: application/json'
    ]);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 5);
    curl_setopt($ch, CURLOPT_TIMEOUT, 15);

    // Execute the request
    wallos_configure_proxy_for($ch);
    $response = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);

    // Close the cURL session
    unset($ch);

    // Check if the message was sent successfully
    if ($response === false || $httpCode < 200 || $httpCode >= 300) {
        die(json_encode([
            "success" => false,
            "message" => translate('notification_failed', $i18n)
        ]));
    } else {
        die(json_encode([
            "success" => true,
            "message" => translate('notification_sent_successfuly', $i18n)
        ]));
    }
}