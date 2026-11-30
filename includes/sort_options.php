<?php $isIncomeSortMenu = !empty($incomeFilterMode); ?>
<div class="sort-options" id="sort-options">
    <ul>
        <li <?= $sortOrder == "name" ? 'class="selected"' : "" ?> onClick="setSortOption('name')" id="sort-name">
            <?= translate('name', $i18n) ?>
        </li>
        <li <?= $sortOrder == "id" ? 'class="selected"' : "" ?> onClick="setSortOption('id')" id="sort-id">
            <?= translate('last_added', $i18n) ?>
        </li>
        <li <?= $sortOrder == "price" ? 'class="selected"' : "" ?> onClick="setSortOption('price')" id="sort-price">
            <?= translate($isIncomeSortMenu ? 'income_amount' : 'price', $i18n) ?>
        </li>
        <li <?= $sortOrder == "next_payment" ? 'class="selected"' : "" ?> onClick="setSortOption('next_payment')"
            id="sort-next_payment"><?= translate($isIncomeSortMenu ? 'next_income_date' : 'next_payment', $i18n) ?></li>
        <li <?= $sortOrder == "payer_user_id" ? 'class="selected"' : "" ?> onClick="setSortOption('payer_user_id')"
            id="sort-payer_user_id"><?= translate($isIncomeSortMenu ? 'received_by' : 'member', $i18n) ?></li>
        <li <?= $sortOrder == "category_id" ? 'class="selected"' : "" ?> onClick="setSortOption('category_id')"
            id="sort-category_id"><?= translate('category', $i18n) ?></li>
        <li <?= $sortOrder == "payment_method_id" ? 'class="selected"' : "" ?> onClick="setSortOption('payment_method_id')"
            id="sort-payment_method_id">
            <?= translate($isIncomeSortMenu ? 'payout_method' : 'payment_method', $i18n) ?>
        </li>
        <?php
        if (!isset($settings['hideDisabledSubscriptions']) || $settings['hideDisabledSubscriptions'] !== 'true') {
            ?>
            <li <?= $sortOrder == "inactive" ? 'class="selected"' : "" ?> onClick="setSortOption('inactive')"
                id="sort-inactive"><?= translate('state', $i18n) ?></li>
            <?php
        }
        ?>
        <li <?= $sortOrder == "alphanumeric" ? 'class="selected"' : "" ?> onClick="setSortOption('alphanumeric')"
            id="sort-alphanumeric"><?= translate('alphanumeric', $i18n) ?></li>
        <li <?= $sortOrder == "renewal_type" ? 'class="selected"' : "" ?> onClick="setSortOption('renewal_type')"
            id="sort-renewal_type"><?= translate('renewal_type', $i18n) ?></li>
    </ul>
</div>