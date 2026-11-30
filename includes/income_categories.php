<?php

require_once __DIR__ . '/subscription_categories.php';

// Replaces the categories of an income item.
function saveIncomeCategories($db, $incomeId, array $categoryIds)
{
    $delete = $db->prepare("DELETE FROM income_categories WHERE income_id = :incomeId");
    $delete->bindValue(':incomeId', $incomeId, SQLITE3_INTEGER);
    $delete->execute();

    $insert = $db->prepare("INSERT OR IGNORE INTO income_categories (income_id, category_id) VALUES (:incomeId, :categoryId)");
    foreach ($categoryIds as $categoryId) {
        $insert->bindValue(':incomeId', $incomeId, SQLITE3_INTEGER);
        $insert->bindValue(':categoryId', $categoryId, SQLITE3_INTEGER);
        $insert->execute();
        $insert->reset();
    }
}

// Category ids per income id, falling back to primary category_id.
function getCategoriesByIncome($db, array $incomes)
{
    $categories = [];
    $ids = array_values(array_filter(array_map(fn($s) => isset($s['id']) ? intval($s['id']) : 0, $incomes)));
    if (count($ids) > 0) {
        $result = $db->query("SELECT income_id, category_id FROM income_categories WHERE income_id IN (" . implode(',', $ids) . ") ORDER BY rowid");
        while ($result && ($row = $result->fetchArray(SQLITE3_ASSOC))) {
            $categories[$row['income_id']][] = intval($row['category_id']);
        }
    }
    foreach ($incomes as $income) {
        $id = $income['id'] ?? null;
        if ($id !== null && !isset($categories[$id]) && !empty($income['category_id'])) {
            $categories[$id] = [intval($income['category_id'])];
        }
    }
    return $categories;
}

// SQL condition matching incomes in any of the given categories.
function incomeCategoryFilterCondition(array $categoryIds, &$params, $idColumn = 'id')
{
    $placeholders = [];
    foreach (array_values($categoryIds) as $i => $categoryId) {
        $placeholders[] = ":incCategoryFilter{$i}";
        $params[":incCategoryFilter{$i}"] = intval($categoryId);
    }
    return "EXISTS (SELECT 1 FROM income_categories ic WHERE ic.income_id = {$idColumn} AND ic.category_id IN (" . implode(',', $placeholders) . "))";
}

?>
