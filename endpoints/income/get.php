<?php
require_once '../../includes/connect_endpoint.php';
require_once '../../includes/markdown.php';
require_once '../../includes/income_payers.php';
require_once '../../includes/income_categories.php';
require_once '../../includes/upcoming_incomes.php';

if (isset($_SESSION['loggedin']) && $_SESSION['loggedin'] === true) {
    if (isset($_GET['id']) && $_GET['id'] != "") {
        $incomeId = intval($_GET['id']);
        $query = "SELECT * FROM incomes WHERE id = :incomeId AND user_id = :userId";
        $stmt = $db->prepare($query);
        $stmt->bindParam(':incomeId', $incomeId, SQLITE3_INTEGER);
        $stmt->bindParam(':userId', $userId, SQLITE3_INTEGER);
        $result = $stmt->execute();

        if ($row = $result->fetchArray(SQLITE3_ASSOC)) {
            $incomeData = [
                'id' => $incomeId,
                'name' => htmlspecialchars_decode($row['name'] ?? ""),
                'logo' => $row['logo'],
                'logo_text_color' => $row['logo_text_color'],
                'logo_variant' => $row['logo_variant'],
                'price' => $row['price'],
                'currency_id' => $row['currency_id'],
                'auto_renew' => $row['auto_renew'],
                'start_date' => $row['start_date'],
                'next_payment' => $row['next_payment'],
                'frequency' => $row['frequency'],
                'cycle' => $row['cycle'],
                'notes' => $row['notes'] ?? "",
                'notes_html' => render_notes_markdown($row['notes'] ?? ""),
                'payment_method_id' => $row['payment_method_id'],
                'payer_user_id' => $row['payer_user_id'],
                'payer_user_ids' => getPayersByIncome($db, [$row])[$row['id']] ?? [],
                'category_id' => $row['category_id'],
                'category_ids' => getCategoriesByIncome($db, [$row])[$row['id']] ?? [],
                'folder_id' => $row['folder_id'],
                'notify' => $row['notify'],
                'inactive' => $row['inactive'],
                'url' => htmlspecialchars_decode($row['url'] ?? ""),
                'notify_days_before' => $row['notify_days_before'],
                'cancellation_date' => $row['cancellation_date'],
                'replacement_income_id' => $row['replacement_income_id'],
                'replacement_subscription_id' => $row['replacement_income_id'],
                'paid_at' => $row['paid_at'],
                'received_this_cycle' => isIncomeReceived($row['paid_at'] ?? null, $row['cycle'], $row['frequency'], $row['next_payment'], $row['auto_renew'] ?? 1),
            ];

            header('Content-Type: application/json');
            echo json_encode($incomeData);
        } else {
            echo translate('error', $i18n);
        }
    } else {
        echo translate('error', $i18n);
    }
} else {
    http_response_code(401);
    header('Content-Type: application/json');
    echo json_encode(['error' => translate('session_expired', $i18n)]);
}
$db->close();
?>
