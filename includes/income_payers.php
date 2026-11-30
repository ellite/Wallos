<?php

require_once __DIR__ . '/subscription_payers.php';

// Replaces the household recipients of an income item.
function saveIncomePayers($db, $incomeId, array $payerIds)
{
    $delete = $db->prepare("DELETE FROM income_payers WHERE income_id = :incomeId");
    $delete->bindValue(':incomeId', $incomeId, SQLITE3_INTEGER);
    $delete->execute();

    $insert = $db->prepare("INSERT OR IGNORE INTO income_payers (income_id, payer_id) VALUES (:incomeId, :payerId)");
    foreach ($payerIds as $payerId) {
        $insert->bindValue(':incomeId', $incomeId, SQLITE3_INTEGER);
        $insert->bindValue(':payerId', $payerId, SQLITE3_INTEGER);
        $insert->execute();
        $insert->reset();
    }
}

// Recipient ids per income id, falling back to primary payer_user_id.
function getPayersByIncome($db, array $incomes)
{
    $payers = [];
    $ids = array_values(array_filter(array_map(fn($s) => isset($s['id']) ? intval($s['id']) : 0, $incomes)));
    if (count($ids) > 0) {
        $result = $db->query("SELECT income_id, payer_id FROM income_payers WHERE income_id IN (" . implode(',', $ids) . ") ORDER BY rowid");
        while ($result && ($row = $result->fetchArray(SQLITE3_ASSOC))) {
            $payers[$row['income_id']][] = intval($row['payer_id']);
        }
    }
    foreach ($incomes as $income) {
        $id = $income['id'] ?? null;
        if ($id !== null && !isset($payers[$id]) && !empty($income['payer_user_id'])) {
            $payers[$id] = [intval($income['payer_user_id'])];
        }
    }
    return $payers;
}

// SQL condition matching incomes received by any of the given household members.
function incomePayerFilterCondition(array $memberIds, &$params, $idColumn = 'id')
{
    $placeholders = [];
    foreach (array_values($memberIds) as $i => $memberId) {
        $placeholders[] = ":incPayerFilter{$i}";
        $params[":incPayerFilter{$i}"] = intval($memberId);
    }
    return "EXISTS (SELECT 1 FROM income_payers ip WHERE ip.income_id = {$idColumn} AND ip.payer_id IN (" . implode(',', $placeholders) . "))";
}

?>
