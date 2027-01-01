<?php
/*
This API Endpoint accepts both POST and GET requests.
It receives the following parameters:
- api_key: the API key of the user (must be user ID 1 / admin).

It returns a JSON object with the following properties:
- success: whether the request was successful (boolean).
- title: the title of the response (string).
- admin_settings: the settings in use, environment variables applied. Secrets
  that are set read as "********".
- managed_fields: settings owned by environment variables, each with the
  variable's name. They cannot be changed through the API.
- current_version: the version running (string).
- unused_logos: how many uploaded logos nothing uses (integer).
- notes: warning messages or additional information (array).

Example response:
{
  "success": true,
  "title": "admin_settings",
  "admin_settings": {
    "registrations_open": 1,
    "max_users": 100,
    "require_email_verification": 1,
    "server_url": "http://example.com",
    "smtp_address": "smtp.example.com",
    "smtp_port": 587,
    "smtp_username": "admin@example.com",
    "smtp_password": "********",
    "from_email": "no-reply@example.com",
    "encryption": "tls",
    "login_disabled": 0,
    "latest_version": "v1.0.0",
    "update_notification": 1,
    "oidc_oauth_enabled": 0,
    "local_webhook_notifications_allowlist": "localhost,127.0.0.1",
    "allow_standard_users_local_webhooks": 0
  },
  "notes": []
}
*/

require_once '../../includes/connect_endpoint.php';
require_once '../../includes/api_helpers.php';
require_once '../../includes/instance_config.php';
require_once '../../includes/ssrf_helper.php';
require_once '../../includes/unused_logos.php';
require '../../includes/version.php';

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

    if ($userId !== 1) {
        $response = [
            "success" => false,
            "title" => "Invalid user"
        ];
        echo json_encode($response);
        exit;
    }

    $configuration = wallos_get_effective_admin_configuration($db);
    $admin_settings = $configuration['settings'];
    $managedFields = $configuration['managed_fields'];

    $allowlist = wallos_get_effective_ssrf_allowlist($db);
    if ($allowlist['is_managed']) {
        $admin_settings['local_webhook_notifications_allowlist'] = $allowlist['raw'];
        $managedFields['local_webhook_notifications_allowlist'] = 'SSRF_ALLOWLIST';
    }

    unset($admin_settings['id']);
    foreach (wallos_instance_config_secrets() as $secret) {
        if (!empty($admin_settings[$secret])) {
            $admin_settings[$secret] = "********";
        }
    }

    $response = [
        "success" => true,
        "title" => "admin_settings",
        "admin_settings" => $admin_settings,
        "managed_fields" => (object) $managedFields,
        "current_version" => $version,
        "unused_logos" => count(wallos_unused_logos($db, '../../images/uploads/logos/')),
        "notes" => $configuration['notes']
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