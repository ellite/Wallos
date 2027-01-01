<?php

require_once '../../includes/connect_endpoint.php';
require_once '../../includes/validate_endpoint.php';
require_once '../../includes/instance_config.php';


$postData = file_get_contents("php://input");
$data = json_decode($postData, true);

// An empty application token means the instance application, if the
// deployment configured one, the same as it does to the test button and the
// cron. The user key stays personal and required. The submitted token is
// what gets stored, so a later instance change still applies.
if (
    !isset($data["user_key"]) || $data["user_key"] == "" ||
    wallos_pushover_token($db, $data["token"] ?? "") === ""
) {
    $response = [
        "success" => false,
        "message" => translate('fill_mandatory_fields', $i18n)
    ];
    echo json_encode($response);
} else {
    $enabled = $data["enabled"];
    $user_key = $data["user_key"];
    $token = $data["token"] ?? "";

    $query = "SELECT COUNT(*) FROM pushover_notifications WHERE user_id = :userId";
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
            $query = "INSERT INTO pushover_notifications (enabled, user_key, token, user_id)
                              VALUES (:enabled, :user_key, :token, :userId)";
        } else {
            $query = "UPDATE pushover_notifications
                              SET enabled = :enabled, user_key = :user_key, token = :token WHERE user_id = :userId";
        }

        $stmt = $db->prepare($query);
        $stmt->bindValue(':enabled', $enabled, SQLITE3_INTEGER);
        $stmt->bindValue(':user_key', $user_key, SQLITE3_TEXT);
        $stmt->bindValue(':token', $token, SQLITE3_TEXT);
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