<?php
require_once '../../includes/connect_endpoint.php';
require_once '../../includes/getdbkeys.php';
require_once '../../includes/income_payers.php';
require_once '../../includes/income_categories.php';

if (!isset($_SESSION['loggedin']) || $_SESSION['loggedin'] !== true) {
    die(json_encode([
        "success" => false,
        "message" => translate('session_expired', $i18n)
    ]));
}

if ($_SERVER["REQUEST_METHOD"] === "POST") {
    $postData = file_get_contents("php://input");
    $data = json_decode($postData, true);

    $id = $data['id'] ?? null;

    $stmt = $db->prepare('SELECT * FROM incomes WHERE id = :id AND user_id = :userId');
    $stmt->bindParam(':id', $id, SQLITE3_INTEGER);
    $stmt->bindParam(':userId', $_SESSION['userId'], SQLITE3_INTEGER);
    $result = $stmt->execute();

    if ($result === false) {
        die(json_encode([
            'success' => false,
            'message' => "Income not found"
        ]));
    }

    $income = $result->fetchArray(SQLITE3_ASSOC);

    if ($income) {
        $income['payer_user'] = payerNamesLabel(getPayersByIncome($db, [$income])[$income['id']] ?? [], array_map(fn($m) => $m['name'] ?? '', $members));
        $income['category'] = payerNamesLabel(getCategoriesByIncome($db, [$income])[$income['id']] ?? [], array_map(fn($c) => $c['name'] ?? '', $categories));
        $income['payment_method'] = $payment_methods[$income['payment_method_id']]['name'] ?? '';
        $income['currency'] = $currencies[$income['currency_id']]['symbol'] ?? '';
        $income['price'] = number_format($income['price'], 2);

        echo json_encode([
            'success' => true,
            'data' => $income
        ]);
    } else {
        echo json_encode([
            'success' => false,
            'message' => "Income not found"
        ]);
    }
}
?>
