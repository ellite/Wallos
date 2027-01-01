<?php
require_once '../../includes/connect_endpoint.php';
require_once '../../includes/validate_endpoint.php';
require_once '../../includes/ssrf_helper.php';
require_once '../../includes/instance_config.php';


$postData = file_get_contents("php://input");
$data = json_decode($postData, true);

// An empty server URL means the instance server, if the deployment
// configured one, the same as it does to the test button and the cron. The
// application token stays personal and required. Validate the resolved
// server, but store the submitted URL so a later instance change applies.
$serverUrl = wallos_gotify_server($db, $data["gotify_url"] ?? "");

if (
    $serverUrl === "" ||
    !isset($data["token"]) || $data["token"] == ""
) {
    $response = [
        "success" => false,
        "message" => translate('fill_mandatory_fields', $i18n)
    ];
    echo json_encode($response);
} else {
    $enabled = $data["enabled"];
    $url = $data["gotify_url"] ?? "";
    $token = $data["token"];
    $ignore_ssl = $data["ignore_ssl"];

    // Validate URL scheme
    $parsedUrl = parse_url($serverUrl);
    if (
        !isset($parsedUrl['scheme']) ||
        !in_array(strtolower($parsedUrl['scheme']), ['http', 'https']) ||
        !filter_var($serverUrl, FILTER_VALIDATE_URL)
    ) {
        die(json_encode([
            "success" => false,
            "message" => translate("error", $i18n)
        ]));
    }

    validate_webhook_url_for_ssrf($serverUrl, $db, $i18n, $userId);

    $query = "SELECT COUNT(*) FROM gotify_notifications WHERE user_id = :userId";
    $stmt = $db->prepare($query);
    $stmt->bindParam(":userId", $userId, SQLITE3_INTEGER);
    $result = $stmt->execute();

    if ($result === false) {
        $response = [
            "success" => false,
            "message" => translate('error_saving_notifications', $i18n)
        ];
        echo json_encode($response);
    } else {
        $row = $result->fetchArray();
        $count = $row[0];
        if ($count == 0) {
            $query = "INSERT INTO gotify_notifications (enabled, url, token, user_id, ignore_ssl)
                              VALUES (:enabled, :url, :token, :userId, :ignore_ssl)";
        } else {
            $query = "UPDATE gotify_notifications
                              SET enabled = :enabled, url = :url, token = :token, ignore_ssl = :ignore_ssl WHERE user_id = :userId";
        }

        $stmt = $db->prepare($query);
        $stmt->bindValue(':enabled', $enabled, SQLITE3_INTEGER);
        $stmt->bindValue(':url', $url, SQLITE3_TEXT);
        $stmt->bindValue(':token', $token, SQLITE3_TEXT);
        $stmt->bindValue(':ignore_ssl', $ignore_ssl, SQLITE3_INTEGER);
        $stmt->bindValue(':userId', $userId, SQLITE3_INTEGER);

        if ($stmt->execute()) {
            $response = [
                "success" => true,
                "message" => translate('notifications_settings_saved', $i18n)
            ];
            echo json_encode($response);
        } else {
            $response = [
                "success" => false,
                "message" => translate('error_saving_notifications', $i18n)
            ];
            echo json_encode($response);
        }
    }
}