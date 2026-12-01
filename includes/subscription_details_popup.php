<?php
/*
  Shared subscription details popup (backdrop + dialog + lookups).
  Include once near the end of the page, before the page's own scripts.
  Requires: $i18n, $version, $subscriptions, and the getdbkeys.php arrays.
  Runs no queries of its own — on some pages $db is already closed here.
*/
require_once __DIR__ . '/getdbkeys.php';
?>

<div class="details-backdrop" id="details-backdrop" onClick="closeSubscriptionDetails()"></div>
<section class="subscription-details" id="subscription-details" role="dialog" aria-modal="true"
  aria-labelledby="details-name">
  <button type="button" class="details-close" onClick="closeSubscriptionDetails()"
    title="<?= translate('cancel', $i18n) ?>">
    <i class="fa-solid fa-xmark"></i>
  </button>
  <header class="details-hero">
    <div class="details-heading">
      <span class="details-logo" id="details-logo"></span>
      <div class="details-chips" id="details-chips"></div>
    </div>
    <h3 id="details-name"></h3>
  </header>
  <div class="details-price-row">
    <span class="details-price" id="details-price"></span>
    <span class="details-cycle" id="details-billing-cycle"></span>
    <button type="button" class="button secondary-button details-action-button details-export-button"
      id="details-export-button" title="<?= translate('export_icalendar', $i18n) ?>"
      aria-label="<?= translate('export_icalendar', $i18n) ?>">
      <i class="fa-solid fa-calendar-plus"></i>
    </button>
    <a class="button secondary-button details-action-button hide" id="details-url-button" href="#" target="_blank"
      rel="noreferrer" title="<?= translate('external_url', $i18n) ?>"
      aria-label="<?= translate('external_url', $i18n) ?>">
      <i class="fa-solid fa-globe"></i>
    </a>
    <button type="button" class="button secondary-button details-action-button details-renew-income-button hide"
      id="details-renew-income-button" title="<?= translate('renew', $i18n) ?>"
      aria-label="<?= translate('renew', $i18n) ?>">
      <i class="fa-solid fa-rotate-right"></i>
    </button>
    <button type="button" class="button secondary-button details-action-button details-mark-paid-button hide"
      id="details-mark-paid-button" title="<?= translate('mark_as_paid', $i18n) ?>"
      aria-label="<?= translate('mark_as_paid', $i18n) ?>">
      <i class="fa-solid fa-circle-check"></i>
    </button>
    <button type="button" class="button secondary-button details-action-button details-unmark-paid-button hide"
      id="details-unmark-paid-button" title="<?= translate('mark_as_unpaid', $i18n) ?>"
      aria-label="<?= translate('mark_as_unpaid', $i18n) ?>">
      <i class="fa-regular fa-circle-xmark"></i>
    </button>
  </div>
  <div class="details-progress-track" id="details-progress-track">
    <span class="details-progress" id="details-progress"></span>
  </div>
  <dl class="details-grid">
    <div class="details-item">
      <dt id="details-next-payment-label"><?= translate('next_payment', $i18n) ?></dt>
      <dd id="details-next-payment"></dd>
    </div>
    <div class="details-item">
      <dt><?= translate('start_date', $i18n) ?></dt>
      <dd id="details-start-date"></dd>
    </div>
    <div class="details-item">
      <dt><?= translate('category', $i18n) ?></dt>
      <dd id="details-category"></dd>
    </div>
    <div class="details-item hide" id="details-folder-item">
      <dt><?= translate('folder', $i18n) ?></dt>
      <dd id="details-folder"></dd>
    </div>
    <div class="details-item">
      <dt id="details-payer-label"><?= translate('paid_by', $i18n) ?></dt>
      <dd id="details-payer"></dd>
    </div>
    <div class="details-item">
      <dt id="details-payment-method-label"><?= translate('payment_method', $i18n) ?></dt>
      <dd id="details-payment-method">
        <img id="details-payment-icon" src="" alt="">
        <span id="details-payment-name"></span>
      </dd>
    </div>
    <div class="details-item">
      <dt><?= translate('notifications', $i18n) ?></dt>
      <dd id="details-notifications"></dd>
    </div>
    <div class="details-item hide" id="details-cancellation-item">
      <dt id="details-cancellation-label"><?= translate('cancellation_notification', $i18n) ?></dt>
      <dd id="details-cancellation"></dd>
    </div>
    <div class="details-item hide" id="details-replacement-item">
      <dt><?= translate('replaced_with', $i18n) ?></dt>
      <dd id="details-replacement"></dd>
    </div>
  </dl>
  <div class="details-notes hide" id="details-notes-item">
    <i class="fa-solid fa-note-sticky"></i>
    <div id="details-notes"></div>
  </div>
</section>

<?php
$detailsLookups = [
  'categories' => new stdClass(),
  'folders' => new stdClass(),
  'members' => new stdClass(),
  'paymentMethods' => new stdClass(),
  'currencies' => new stdClass(),
  'subscriptionNames' => new stdClass(),
  'incomeNames' => new stdClass(),
  'cycles' => [
    1 => ['one' => translate('Daily', $i18n), 'many' => translate('days', $i18n)],
    2 => ['one' => translate('Weekly', $i18n), 'many' => translate('weeks', $i18n)],
    3 => ['one' => translate('Monthly', $i18n), 'many' => translate('months', $i18n)],
    4 => ['one' => translate('Yearly', $i18n), 'many' => translate('years', $i18n)],
    5 => ['one' => translate('One-time', $i18n), 'many' => translate('One-time', $i18n)],
  ],
  'i18n' => [
    'automatic' => translate('automatic', $i18n),
    'manual_renewal' => translate('manual_renewal', $i18n),
    'inactive' => translate('disabled', $i18n),
    'one_time' => translate('One-time', $i18n),
    'enabled' => translate('enabled', $i18n),
    'disabled' => translate('disabled', $i18n),
    'on_due_date' => translate('on_due_date', $i18n),
    'day_before' => translate('day_before', $i18n),
    'days_before' => translate('days_before', $i18n),
    'none' => translate('none', $i18n),
    'paid' => translate('paid', $i18n),
    'received' => translate('received', $i18n),
    'pending_confirmation' => translate('pending_confirmation', $i18n),
    'auto_credit_on_date' => translate('auto_credit_on_date', $i18n),
    'manual_confirmation' => translate('manual_confirmation', $i18n),
    'next_payment_label' => translate('next_payment', $i18n),
    'next_income_label' => translate('next_income_date', $i18n),
    'income_date_label' => translate('income_date', $i18n),
    'paid_by_label' => translate('paid_by', $i18n),
    'received_by_label' => translate('received_by', $i18n),
    'payment_method_label' => translate('payment_method', $i18n),
    'payout_method_label' => translate('payout_method', $i18n),
    'mark_as_paid' => translate('mark_as_paid', $i18n),
    'mark_as_unpaid' => translate('mark_as_unpaid', $i18n),
    'mark_as_received' => translate('mark_as_received', $i18n),
    'mark_as_unreceived' => translate('mark_as_unreceived', $i18n),
    'cancellation_notification' => translate('cancellation_notification', $i18n),
    'end_date_notification' => translate('end_date_notification', $i18n),
  ],
];
foreach ($categories as $categoryId => $category) {
  $detailsLookups['categories']->{$categoryId} = $category['name'];
}
foreach ($folders as $folderId => $folder) {
  $detailsLookups['folders']->{$folderId} = [
    'name' => $folder['name'],
    'color' => $folder['color'],
  ];
}
foreach ($members as $memberId => $member) {
  $detailsLookups['members']->{$memberId} = $member['name'];
}
foreach ($payment_methods as $paymentMethodId => $paymentMethod) {
  $paymentIconFolder = (strpos($paymentMethod['icon'], 'images/uploads/icons/') !== false) ? "" : "images/uploads/logos/";
  $detailsLookups['paymentMethods']->{$paymentMethodId} = [
    'name' => $paymentMethod['name'],
    'icon' => $paymentIconFolder . $paymentMethod['icon'],
  ];
}
foreach ($currencies as $currencyId => $currency) {
  $detailsLookups['currencies']->{$currencyId} = [
    'code' => $currency['code'],
    'symbol' => $currency['symbol'],
  ];
}
foreach (($subscriptions ?? []) as $detailsSubscription) {
  $detailsLookups['subscriptionNames']->{$detailsSubscription['id']} = $detailsSubscription['name'];
}
foreach (($incomes ?? []) as $detailsIncome) {
  $detailsLookups['incomeNames']->{$detailsIncome['id']} = $detailsIncome['name'];
}
?>
<script>
  window.subscriptionLookups = <?= json_encode($detailsLookups, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) ?>;
</script>
<script src="scripts/paid-actions.js?<?= $version ?>"></script>
<script src="scripts/subscription-details.js?<?= $version ?>"></script>
