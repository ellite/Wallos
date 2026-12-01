const fallbackI18n = {
    income_deleted: "Income deleted",
    error_deleting_income: "Error deleting income",
    failed_to_load_income: "Failed to load income",
    edit_income: "Edit income",
    add_income: "Add income",
    confirm_delete_income: "Are you sure you want to delete this income entry?",
    no_incomes_selected: "No income entries selected",
    confirm_bulk_delete_income: "Delete {count} income entry(ies)? This cannot be undone.",
};

function translate(key) {
    if (i18n[key]) {
        return i18n[key];
    } else if (fallbackI18n[key]) {
        return fallbackI18n[key];
    } else {
        return "[Translation Missing]";
    }
}
