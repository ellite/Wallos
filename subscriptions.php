<?php

require_once 'includes/header.php';
require_once 'includes/getdbkeys.php';
require_once 'includes/logo_theme_variant.php';

include_once 'includes/list_subscriptions.php';
require_once 'includes/variable_pricing.php';
require_once 'includes/subscription_payers.php';
require_once 'includes/subscription_categories.php';

$sort = "next_payment";
$sortOrder = $sort;

if ($settings['disabledToBottom'] === 'true') {
  $sql = "SELECT * FROM subscriptions WHERE user_id = :userId ORDER BY inactive ASC, next_payment ASC";
} else {
  $sql = "SELECT * FROM subscriptions WHERE user_id = :userId ORDER BY next_payment ASC, inactive ASC";
}

$params = array();

if (isset($_COOKIE['sortOrder']) && $_COOKIE['sortOrder'] != "") {
  $sort = $_COOKIE['sortOrder'] ?? 'next_payment';
}

$sortOrder = $sort;
$allowedSortCriteria = ['name', 'id', 'next_payment', 'price', 'payer_user_id', 'category_id', 'payment_method_id', 'inactive', 'alphanumeric', 'renewal_type'];
$order = ($sort == "price" || $sort == "id") ? "DESC" : "ASC";

if ($sort == "alphanumeric") {
  $sort = "name";
}

if (!in_array($sort, $allowedSortCriteria)) {
  $sort = "next_payment";
}

if ($sort == "renewal_type") {
  $sort = "auto_renew";
}

$sql = "SELECT * FROM subscriptions WHERE user_id = :userId";

if (isset($_GET['member'])) {
  $memberIds = explode(',', $_GET['member']);
  $sql .= " AND " . payerFilterCondition($memberIds, $params);
}

if (isset($_GET['category'])) {
  $categoryIds = explode(',', $_GET['category']);
  $sql .= " AND " . categoryFilterCondition($categoryIds, $params);
}

if (isset($_GET['folder'])) {
  $folderIds = explode(',', $_GET['folder']);
  $placeholders = array_map(function ($key) {
    return ":folder{$key}";
  }, array_keys($folderIds));

  $sql .= " AND folder_id IN (" . implode(',', $placeholders) . ")";

  foreach ($folderIds as $key => $folderId) {
    $params[":folder{$key}"] = $folderId;
  }
}

if (isset($_GET['payment'])) {
  $paymentIds = explode(',', $_GET['payment']);
  $placeholders = array_map(function ($key) {
    return ":payment{$key}";
  }, array_keys($paymentIds));

  $sql .= " AND payment_method_id IN (" . implode(',', $placeholders) . ")";

  foreach ($paymentIds as $key => $paymentId) {
    $params[":payment{$key}"] = $paymentId;
  }
}

if (!isset($settings['hideDisabledSubscriptions']) || $settings['hideDisabledSubscriptions'] !== 'true') {
  if (isset($_GET['state']) && $_GET['state'] != "") {
    $sql .= " AND inactive = :inactive";
    $params[':inactive'] = $_GET['state'];
  }
}

$orderByClauses = [];

if ($settings['disabledToBottom'] === 'true') {
  if (in_array($sort, ["payer_user_id", "category_id", "payment_method_id"])) {
    $orderByClauses[] = "$sort $order";
    $orderByClauses[] = "inactive ASC";
  } else {
    $orderByClauses[] = "inactive ASC";
    $orderByClauses[] = "$sort $order";
  }
} else {
  $orderByClauses[] = "$sort $order";
  if ($sort != "inactive") {
    $orderByClauses[] = "inactive ASC";
  }
}

if ($sort != "next_payment") {
  $orderByClauses[] = "next_payment ASC";
}

$sql .= " ORDER BY " . implode(", ", $orderByClauses);

$stmt = $db->prepare($sql);
$stmt->bindValue(':userId', $userId, SQLITE3_INTEGER);

if (!empty($params)) {
  foreach ($params as $key => $value) {
    $stmt->bindValue($key, $value, SQLITE3_INTEGER);
  }
}

$result = $stmt->execute();
if ($result) {
  $subscriptions = array();
  while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
    $subscriptions[] = $row;
  }
}

$payersBySubscription = getPayersBySubscription($db, $subscriptions);
$categoriesBySubscription = getCategoriesBySubscription($db, $subscriptions);

foreach ($subscriptions as $subscription) {
  foreach ($payersBySubscription[$subscription['id']] ?? [] as $memberId) {
    if (isset($members[$memberId])) {
      $members[$memberId]['count']++;
    }
  }
  foreach ($categoriesBySubscription[$subscription['id']] ?? [] as $categoryId) {
    if (isset($categories[$categoryId])) {
      $categories[$categoryId]['count']++;
    }
  }
  $paymentMethodId = $subscription['payment_method_id'];
  if (isset($payment_methods[$paymentMethodId ?? ""])) {
    $payment_methods[$paymentMethodId ?? ""]['count']++;
  }
}

if ($sortOrder == "category_id") {
  usort($subscriptions, function ($a, $b) use ($categories) {
    return ($categories[$a['category_id'] ?? ""]['order'] ?? PHP_INT_MAX) <=> ($categories[$b['category_id'] ?? ""]['order'] ?? PHP_INT_MAX);
  });
}

if ($sortOrder == "payment_method_id") {
  usort($subscriptions, function ($a, $b) use ($payment_methods) {
    return ($payment_methods[$a['payment_method_id'] ?? ""]['order'] ?? PHP_INT_MAX) <=> ($payment_methods[$b['payment_method_id'] ?? ""]['order'] ?? PHP_INT_MAX);
  });
}

// Folder cards always show each folder's full totals, whatever the list filters are.
$folderStats = calculateFolderStats($db, $userId, $folders, $mainCurrencyId);

$headerClass = count($subscriptions) > 0 ? "main-actions" : "main-actions hidden";

$subscriptionsView = (isset($_COOKIE['subscriptionsView']) && $_COOKIE['subscriptionsView'] === 'grid') ? 'grid' : 'list';
?>
<style>
  .logo-preview:after {
    content: '<?= translate('upload_logo', $i18n) ?>';
  }
</style>

<section class="contain">
  <header class="<?= $headerClass ?>" id="main-actions">
    <div class="main-actions-primary">
      <button class="button secondary-button bulk-mode-button bulk-mode-button-mobile"
        title="<?= translate('bulk_actions', $i18n) ?>" onClick="toggleBulkMode()">
        <i class="fa-solid fa-square-check"></i>
      </button>
      <button class="button" onClick="addSubscription()">
        <i class="fa-solid fa-circle-plus"></i>
        <?= translate('new_subscription', $i18n) ?>
      </button>
    </div>
    <div class="top-actions">
      <button class="button secondary-button mobile-search-toggle" id="mobile-search-toggle"
        title="<?= translate('search', $i18n) ?>" onClick="toggleMobileSearch()">
        <i class="fa-solid fa-magnifying-glass"></i>
      </button>
      <div class="search">
        <input type="text" autocomplete="off" name="search" id="search" placeholder="<?= translate('search', $i18n) ?>"
          onkeyup="searchSubscriptions()" />
        <span class="fa-solid fa-magnifying-glass search-icon"></span>
        <span class="fa-solid fa-xmark clear-search" onClick="clearSearch()"></span>
      </div>

      <div class="filtermenu on-dashboard">
        <button class="button secondary-button" id="filtermenu-button" title="<?= translate("filter", $i18n) ?>">
          <i class="fa-solid fa-filter"></i>
        </button>
        <?php include 'includes/filters_menu.php'; ?>
      </div>

      <div class="sort-container">
        <button class="button secondary-button" value="Sort" onClick="toggleSortOptions()" id="sort-button"
          title="<?= translate('sort', $i18n) ?>">
          <i class="fa-solid fa-arrow-down-wide-short"></i>
        </button>
        <?php include 'includes/sort_options.php'; ?>
      </div>

      <div class="view-toggle" id="view-toggle">
        <button type="button" class="view-toggle-button<?= $subscriptionsView === 'list' ? ' selected' : '' ?>"
          id="view-list-button" title="<?= translate('list_view', $i18n) ?>" onClick="setSubscriptionsView('list')">
          <i class="fa-solid fa-list"></i>
        </button>
        <button type="button" class="view-toggle-button<?= $subscriptionsView === 'grid' ? ' selected' : '' ?>"
          id="view-grid-button" title="<?= translate('grid_view', $i18n) ?>" onClick="setSubscriptionsView('grid')">
          <i class="fa-solid fa-table-cells-large"></i>
        </button>
      </div>

      <button class="button secondary-button bulk-mode-button bulk-mode-button-desktop"
        title="<?= translate('bulk_actions', $i18n) ?>" onClick="toggleBulkMode()">
        <i class="fa-solid fa-square-check"></i>
      </button>
    </div>
  </header>
  <div class="bulk-toolbar" id="bulk-toolbar">
    <label class="bulk-select-all">
      <input type="checkbox" id="bulk-select-all" onChange="toggleBulkSelectAll(this.checked)">
      <?= translate('select_all', $i18n) ?>
    </label>
    <span id="bulk-selected-count"></span>
    <select id="bulk-action" onChange="updateBulkActionValue()">
      <option value=""><?= translate('select_action', $i18n) ?></option>
      <option value="enable_notifications"><?= translate('bulk_enable_notifications', $i18n) ?></option>
      <option value="disable_notifications"><?= translate('bulk_disable_notifications', $i18n) ?></option>
      <option value="set_notify_days"><?= translate('set_notification_timing', $i18n) ?></option>
      <option value="set_category"><?= translate('set_category', $i18n) ?></option>
      <option value="set_payment_method"><?= translate('set_payment_method', $i18n) ?></option>
      <option value="delete"><?= translate('delete', $i18n) ?></option>
    </select>
    <select id="bulk-notify-days" hidden>
      <option value="-1"><?= translate('default_value_from_settings', $i18n) ?></option>
      <option value="0"><?= translate('on_due_date', $i18n) ?></option>
      <option value="1">1 <?= translate('day_before', $i18n) ?></option>
      <?php
      for ($i = 2; $i <= 180; $i++) {
        ?>
        <option value="<?= $i ?>"><?= $i ?> <?= translate('days_before', $i18n) ?></option>
        <?php
      }
      ?>
    </select>
    <select id="bulk-category" hidden>
      <?php
      foreach ($categories as $category) {
        ?>
        <option value="<?= $category['id'] ?>"><?= htmlSafe($category['name']) ?></option>
        <?php
      }
      ?>
    </select>
    <select id="bulk-payment-method" hidden>
      <?php
      foreach ($payment_methods as $payment) {
        ?>
        <option value="<?= $payment['id'] ?>"><?= htmlSafe($payment['name']) ?></option>
        <?php
      }
      ?>
    </select>
    <button class="button mobile-grow" id="bulk-apply" onClick="applyBulkAction()" disabled><?= translate('apply', $i18n) ?></button>
    <button class="button secondary-button mobile-grow" onClick="toggleBulkMode()"><?= translate('cancel', $i18n) ?></button>
  </div>
  <?php
  if (count($folders) > 0) {
    ?>
    <div class="folder-cards" id="folder-cards">
      <?php
      foreach ($folders as $folder) {
        $selectedClass = '';
        if (isset($_GET['folder'])) {
          $selectedFolderIds = explode(',', $_GET['folder']);
          if (in_array($folder['id'], $selectedFolderIds)) {
            $selectedClass = ' selected';
          }
        }
        $folderTotal = categoryMonthlyTotal($folderStats[$folder['id']] ?? [], $mainCurrencyId);
        ?>
        <button type="button" class="folder-card<?= $selectedClass ?>" data-folderid="<?= $folder['id'] ?>"
          style="--folder-color: <?= htmlspecialchars($folder['color']) ?>">
          <span class="folder-card-header">
            <span class="folder-card-name"><?= htmlSafe($folder['name']) ?></span>
            <span class="folder-card-check"><i class="fa-solid fa-circle-check"></i></span>
          </span>
          <span class="folder-card-meta"><?= $folderStats[$folder['id']]['count'] ?? 0 ?> <?= translate('subscriptions', $i18n) ?></span>
          <span class="folder-card-total" <?= $folderTotal === null ? 'hidden' : '' ?>>
            <?= $folderTotal === null ? '' : formatPrice($folderTotal[0], $currencies[$folderTotal[1]]['code'], $currencies) ?>
            <span class="folder-card-total-period">/ <?= translate('per_month', $i18n) ?></span>
          </span>
        </button>
        <?php
      }
      ?>
    </div>
    <?php
  }
  ?>
  <div class="subscriptions<?= $subscriptionsView === 'grid' ? ' grid-view' : '' ?>" id="subscriptions">
    <?php
    $formatter = new IntlDateFormatter(
      'en', // Force English locale
      IntlDateFormatter::SHORT,
      IntlDateFormatter::NONE,
      null,
      null,
      'MMM d, yyyy'
    );

    $print = [];
    $priceHistoryIndex = load_price_history_index($db, (int) $userId);
    foreach ($subscriptions as $subscription) {
      if ($subscription['inactive'] == 1 && isset($settings['hideDisabledSubscriptions']) && $settings['hideDisabledSubscriptions'] === 'true') {
        continue;
      }
      $id = $subscription['id'];
      $print[$id]['id'] = $id;
      $print[$id]['logo'] = $subscription['logo'] != "" ? "images/uploads/logos/" . $subscription['logo'] : "";
      $print[$id]['logo_text_color'] = $subscription['logo_text_color'] ?? null;
      $print[$id]['logo_variant'] = !empty($subscription['logo_variant']) ? "images/uploads/logos/" . $subscription['logo_variant'] : null;
      $print[$id]['name'] = $subscription['name'];
      $cycle = $subscription['cycle'];
      $frequency = $subscription['frequency'];
      $print[$id]['billing_cycle'] = getBillingCycle($cycle, $frequency, $i18n);
      $print[$id]['one_time'] = ($cycle == 5);
      $paymentMethodId = $subscription['payment_method_id'];
      $print[$id]['currency_code'] = $currencies[$subscription['currency_id']]['code'];
      $currencyId = $subscription['currency_id'];
      $print[$id]['auto_renew'] = $subscription['auto_renew'];
      $next_payment_timestamp = strtotime($subscription['next_payment']);
      $formatted_date = $formatter->format($next_payment_timestamp);
      $print[$id]['next_payment'] = $formatted_date;
      $paymentIcon = $payment_methods[$paymentMethodId ?? ""]['icon'] ?? "";
      $paymentIconFolder = (strpos($paymentIcon, 'images/uploads/icons/') !== false) ? "" : "images/uploads/logos/";
      $print[$id]['payment_method_icon'] = $paymentIcon === "" ? "" : $paymentIconFolder . $paymentIcon;
      $print[$id]['payment_method_name'] = $payment_methods[$paymentMethodId ?? ""]['name'] ?? "";
      $print[$id]['payment_method_id'] = $paymentMethodId;
      $print[$id]['category_id'] = $subscription['category_id'];
      $print[$id]['category_ids'] = $categoriesBySubscription[$id] ?? [];
      $print[$id]['folder_id'] = $subscription['folder_id'] ?? null;
      $print[$id]['payer_user_id'] = $subscription['payer_user_id'];
      $hasVariablePrice = subscription_has_variable_price($subscription);
      $effectivePrice = effective_subscription_price($subscription, date('Y-m'), $priceHistoryIndex);
      $print[$id]['price'] = $effectivePrice;
      $print[$id]['has_variable_price'] = $hasVariablePrice ? 1 : 0;
      $print[$id]['payer_user_ids'] = $payersBySubscription[$id] ?? [];
      $subscription['price'] = $effectivePrice;
      if ($sort === 'category_id') {
        addCategoryMonthlyCost($categories, $subscription, $print[$id]['category_ids'], $mainCurrencyId, $db);
      } else {
        $print[$id]['sort_price'] = getSortPrice($subscription['price'], $subscription['currency_id'], $mainCurrencyId, $cycle, $frequency, $settings, $db);
      }
      $print[$id]['progress'] = getSubscriptionProgress($cycle, $frequency, $subscription['next_payment'], $subscription['anchor_date']);
      $print[$id]['inactive'] = $subscription['inactive'];
      $print[$id]['paid_this_cycle'] = isPaidThisCycle($subscription['paid_at'] ?? null, $cycle, $frequency, $subscription['next_payment'], $subscription['anchor_date']);
      $print[$id]['url'] = $subscription['url'];
      $print[$id]['notes'] = $subscription['notes'];
      $print[$id]['replacement_subscription_id'] = $subscription['replacement_subscription_id'];

      if (isset($settings['convertCurrency']) && $settings['convertCurrency'] === 'true' && $currencyId != $mainCurrencyId
          && hasExchangeRate($currencyId, $db, $userId)) {
        $print[$id]['price'] = getPriceConverted($print[$id]['price'], $currencyId, $db);
        $print[$id]['currency_code'] = $currencies[$mainCurrencyId]['code'];
      }
      $print[$id]['price'] = $hasVariablePrice ? $print[$id]['price'] : getDisplayPrice($print[$id]['price'], $cycle, $frequency, $settings);
      if (isset($settings['showOriginalPrice']) && $settings['showOriginalPrice'] === 'true') {
        $print[$id]['original_price'] = $effectivePrice;
        $print[$id]['original_currency_code'] = $currencies[$subscription['currency_id']]['code'];
      }
    }

    if ($sortOrder == "alphanumeric") {
      usort($print, function ($a, $b) {
        return strnatcmp(strtolower($a['name']), strtolower($b['name']));
      });
      if ($settings['disabledToBottom'] === 'true') {
        usort($print, function ($a, $b) {
          return $a['inactive'] - $b['inactive'];
        });
      }
    }

    if (isset($print)) {
      printSubscriptions($print, $sort, $categories, $folders, $members, $i18n, $colorTheme, "", $settings['disabledToBottom'], $settings['mobileNavigation'], $settings['showSubscriptionProgress'], $currencies, $lang, $mainCurrencyId);
    }

    $googleSearchEnabled = false;
    if ($db->querySingle("SELECT COUNT(*) FROM sqlite_master WHERE type='table' AND name='google_search'") > 0) {
      $googleSearchStmt = $db->prepare("SELECT COUNT(*) AS count FROM google_search WHERE user_id = :userId AND api_key != ''");
      $googleSearchStmt->bindValue(':userId', $userId, SQLITE3_INTEGER);
      $googleSearchResult = $googleSearchStmt->execute();
      if ($googleSearchResult) {
        $googleSearchRow = $googleSearchResult->fetchArray(SQLITE3_ASSOC);
        $googleSearchEnabled = $googleSearchRow && $googleSearchRow['count'] > 0;
      }
    }

    $db->close();

    if (count($subscriptions) == 0) {
      ?>
      <div class="empty-page">
        <img src="images/siteimages/empty.png" alt="<?= translate('empty_page', $i18n) ?>" />
        <p>
          <?= translate('no_subscriptions_yet', $i18n) ?>
        </p>
        <button class="button" onClick="addSubscription()">
          <i class="fa-solid fa-circle-plus"></i>
          <?= translate('add_first_subscription', $i18n) ?>
        </button>
      </div>
      <?php
    }
    ?>
  </div>
</section>
<section class="subscription-form" id="subscription-form">
  <header>
    <h3 id="form-title"><?= translate('add_subscription', $i18n) ?></h3>
    <span class="fa-solid fa-xmark close-form" onClick="closeAddSubscription()"></span>
  </header>
  <form action="endpoints/subscription/add.php" method="post" id="subs-form">

    <div class="form-group-inline">
      <input type="text" id="name" name="name" autocomplete="off"
        placeholder="<?= translate('subscription_name', $i18n) ?>"
        onchange="setSearchButtonStatus()" onkeypress="this.onchange();" onpaste="this.onchange();"
        oninput="this.onchange();" required>
      <label for="logo" class="logo-preview">
        <img src="" alt="<?= translate('logo_preview', $i18n) ?>" id="form-logo">
      </label>
      <input type="file" id="logo" name="logo" accept="image/jpeg, image/png, image/gif, image/webp, image/svg+xml"
        onchange="handleFileSelect(event)" class="hidden-input">
      <input type="hidden" id="logo-url" name="logo-url">
      <div id="logo-search-button" class="image-button medium disabled" title="<?= translate('search_logo', $i18n) ?>"
        onClick="searchLogo()">
        <i class="fa-solid fa-magnifying-glass"></i>
      </div>
      <input type="hidden" id="id" name="id">
      <div class="logo-search-backdrop" id="logo-search-backdrop" onClick="closeLogoSearch()"></div>
      <div id="logo-search-results" class="logo-search"<?= !empty($googleSearchEnabled) ? ' data-google-search="1"' : '' ?>>
        <button type="button" class="close-logo-search" onClick="closeLogoSearch()" title="<?= translate('cancel', $i18n) ?>">
          <i class="fa-solid fa-xmark"></i>
        </button>
        <header>
          <h3 id="logo-search-title" data-title="<?= translate('web_search', $i18n) ?>">
            <?= translate('web_search', $i18n) ?>
          </h3>
        </header>
        <div class="logo-search-controls">
          <div class="logo-search-query">
            <input type="text" id="logo-search-query" autocomplete="off" inputmode="search"
              placeholder="<?= translate('search_logo', $i18n) ?>"
              aria-label="<?= translate('search_logo', $i18n) ?>">
            <button type="button" id="logo-search-submit" title="<?= translate('search', $i18n) ?>">
              <i class="fa-solid fa-magnifying-glass"></i>
            </button>
          </div>
          <div id="logo-search-nav" class="logo-search-nav"></div>
        </div>
        <div id="logo-search-images"></div>
      </div>
    </div>

    <div class="form-group-inline">
      <input type="number" step="0.01" id="price" name="price" autocomplete="off"
        placeholder="<?= translate('price', $i18n) ?>" required>
      <select id="currency" name="currency_id" placeholder="<?= translate('add_subscription', $i18n) ?>">
        <?php
        foreach ($currencies as $currency) {
          $selected = ($currency['id'] == $main_currency) ? 'selected' : '';
          ?>
          <option value="<?= $currency['id'] ?>" <?= $selected ?>><?= $currency['name'] ?></option>
          <?php
        }
        ?>
      </select>
    </div>

    <div class="form-group">
      <div class="inline grow">
        <input type="checkbox" id="has_variable_price" name="has_variable_price"
          onchange="togglePriceHistorySection()">
        <label for="has_variable_price" class="grow"><?= translate('variable_price', $i18n) ?></label>
      </div>
      <details id="price-history-section" class="price-history-section" style="display:none;"
        data-limit="<?= WALLOS_PRICE_HISTORY_LIMIT ?>"
        data-monthly-only="<?= htmlspecialchars(translate('variable_price_monthly_only', $i18n), ENT_QUOTES, 'UTF-8') ?>"
        data-limit-message="<?= htmlspecialchars(translate('price_history_limit', $i18n), ENT_QUOTES, 'UTF-8') ?>"
        data-invalid-message="<?= htmlspecialchars(translate('price_history_invalid', $i18n), ENT_QUOTES, 'UTF-8') ?>"
        data-duplicate-message="<?= htmlspecialchars(translate('price_history_duplicate', $i18n), ENT_QUOTES, 'UTF-8') ?>"
        data-amount-placeholder="<?= translate('price_history_amount', $i18n) ?>"
        data-note-placeholder="<?= translate('price_history_note', $i18n) ?>"
        data-remove-label="<?= translate('price_history_remove', $i18n) ?>">
        <summary><?= translate('price_history_label', $i18n) ?> <span id="price-history-count"></span></summary>
        <div class="price-history-content">
        <label for="price_history_fallback"><?= translate('price_history_missing_month', $i18n) ?></label>
        <select id="price_history_fallback" name="price_history_fallback">
          <option value="previous"><?= translate('price_history_use_previous', $i18n) ?></option>
          <option value="base"><?= translate('price_history_use_base', $i18n) ?></option>
        </select>
        <p class="price-history-hint"><?= translate('variable_price_hint', $i18n) ?></p>
        <input type="hidden" id="price_history" name="price_history" value="[]">
        <div id="price-history-rows"></div>
        <button type="button" class="button secondary-button thin" onclick="addPriceHistoryRow()">
          <i class="fa-solid fa-circle-plus"></i>
          <?= translate('price_history_add', $i18n) ?>
        </button>
        </div>
      </details>
    </div>

    <div class="form-group">
      <div class="inline">
        <div class="split66">
          <label for="cycle"><?= translate('payment_every', $i18n) ?></label>
          <div class="inline">
            <select id="frequency" name="frequency" placeholder="<?= translate('frequency', $i18n) ?>">
              <?php
              for ($i = 1; $i <= 366; $i++) {
                ?>
                <option value="<?= $i ?>"><?= $i ?></option>
                <?php
              }
              ?>
            </select>
            <select id="cycle" name="cycle" placeholder="Cycle">
              <?php
              foreach ($cycles as $cycle) {
                ?>
                <option value="<?= $cycle['id'] ?>" <?= $cycle['id'] == 3 ? "selected" : "" ?>>
                  <?= translate(strtolower($cycle['name']), $i18n) ?>
                </option>
                <?php
              }
              ?>
            </select>
          </div>
        </div>
        <div class="split33" id="auto-renew-group">
          <label><?= translate('auto_renewal', $i18n) ?></label>
          <div class="inline height50">
            <input type="checkbox" id="auto_renew" name="auto_renew" checked>
            <label for="auto_renew"><?= translate('automatically_renews', $i18n) ?></label>
          </div>
        </div>
      </div>
    </div>

    <div class="form-group">
      <div class="inline">
        <div class="split50">
          <label for="start_date"><?= translate('start_date', $i18n) ?></label>
          <div class="date-wrapper">
            <input type="date" id="start_date" name="start_date" autocomplete="off">
          </div>
        </div>
        <button type="button" id="autofill-next-payment-button"
          class="button secondary-button autofill-next-payment hideOnMobile"
          title="<?= translate('calculate_next_payment_date', $i18n) ?>" onClick="autoFillNextPaymentDate(event)">
          <i class="fa-solid fa-wand-magic-sparkles"></i>
        </button>
        <div class="split50">
          <label for="next_payment" class="split-label">
            <span id="next-payment-label-recurring"><?= translate('next_payment', $i18n) ?></span>
            <span id="next-payment-label-onetime" style="display:none"><?= translate('payment_date', $i18n) ?></span>
            <div id="autofill-next-payment-button" class="autofill-next-payment hideOnDesktop"
              title="<?= translate('calculate_next_payment_date', $i18n) ?>" onClick="autoFillNextPaymentDate(event)">
              <i class="fa-solid fa-wand-magic-sparkles"></i>
            </div>
          </label>
          <div class="date-wrapper">
            <input type="date" id="next_payment" name="next_payment" autocomplete="off" required>
          </div>
        </div>
      </div>
    </div>

    <div class="form-group">
      <div class="inline">
        <div class="split50">
          <label for="payment_method"><?= translate('payment_method', $i18n) ?></label>
          <select id="payment_method" name="payment_method_id">
            <?php
            foreach ($payment_methods as $payment) {
              ?>
              <option value="<?= $payment['id'] ?>">
                <?= htmlSafe($payment['name']) ?>
              </option>
              <?php
            }
            ?>
          </select>
        </div>
        <div class="split50">
          <label for="payer_user_toggle"><?= translate('paid_by', $i18n) ?></label>
          <div class="multi-select" id="payer_user_select" data-placeholder="<?= translate('none', $i18n) ?>">
            <button type="button" class="multi-select-toggle" id="payer_user_toggle" aria-haspopup="listbox"
              aria-expanded="false" aria-controls="payer_user_options">
              <span class="multi-select-label"></span>
            </button>
            <ul class="multi-select-options" id="payer_user_options" role="listbox" aria-multiselectable="true"
              aria-labelledby="payer_user_toggle" tabindex="-1" hidden>
              <?php
              foreach ($members as $member) {
                ?>
                <li role="option" aria-selected="false" data-value="<?= $member['id'] ?>">
                  <span class="multi-select-check"></span>
                  <span class="multi-select-name"><?= htmlSafe($member['name']) ?></span>
                </li>
                <?php
              }
              ?>
            </ul>
            <input type="hidden" name="payer_user_id" id="payer_user" value="">
          </div>
        </div>
      </div>
    </div>

    <div class="form-group">
      <label for="category_toggle"><?= translate('category', $i18n) ?></label>
      <div class="multi-select" id="category_select" data-placeholder="<?= translate('none', $i18n) ?>">
        <button type="button" class="multi-select-toggle" id="category_toggle" aria-haspopup="listbox"
          aria-expanded="false" aria-controls="category_options">
          <span class="multi-select-label"></span>
        </button>
        <ul class="multi-select-options" id="category_options" role="listbox" aria-multiselectable="true"
          aria-labelledby="category_toggle" tabindex="-1" hidden>
          <?php
          // The account's oldest category is "No category".
          $noCategoryId = $categories ? min(array_column($categories, 'id')) : null;
          foreach ($categories as $category) {
            ?>
            <li role="option" aria-selected="false" data-value="<?= $category['id'] ?>" <?= $category['id'] == $noCategoryId ? 'data-none' : '' ?>>
              <span class="multi-select-check"></span>
              <span class="multi-select-name"><?= htmlSafe($category['name']) ?></span>
            </li>
            <?php
          }
          ?>
        </ul>
        <input type="hidden" name="category_id" id="category" value="">
      </div>
    </div>

    <?php
    if (count($folders) > 0) {
      ?>
      <div class="form-group">
        <label for="folder"><?= translate('folder', $i18n) ?></label>
        <select id="folder" name="folder_id">
          <option value="0"><?= translate('no_folder', $i18n) ?></option>
          <?php
          foreach ($folders as $folder) {
            ?>
            <option value="<?= $folder['id'] ?>">
              <?= htmlSafe($folder['name']) ?>
            </option>
            <?php
          }
          ?>
        </select>
      </div>
      <?php
    }
    ?>

    <div class="form-group-inline grow" id="notifications-group">
      <input type="checkbox" id="notifications" name="notifications" onchange="toggleNotificationDays()">
      <label for="notifications" class="grow"><?= translate('enable_notifications', $i18n) ?></label>
    </div>

    <div class="form-group" id="notify-days-cancellation-group">
      <div class="inline">
        <div class="split66 mobile-split-50">
          <label for="notify_days_before"><?= translate('notify_me', $i18n) ?></label>
          <select id="notify_days_before" name="notify_days_before" disabled>
            <option value="-1"><?= translate('default_value_from_settings', $i18n) ?></option>
            <option value="0"><?= translate('on_due_date', $i18n) ?></option>
            <option value="1">1 <?= translate('day_before', $i18n) ?></option>
            <?php
            for ($i = 2; $i <= 180; $i++) {
              ?>
              <option value="<?= $i ?>"><?= $i ?>   <?= translate('days_before', $i18n) ?></option>
              <?php
            }
            ?>
          </select>
        </div>
        <div class="split33 mobile-split-50">
          <label for="cancellation_date"><?= translate('cancellation_notification', $i18n) ?></label>
          <div class="date-wrapper">
            <input type="date" id="cancellation_date" name="cancellation_date" autocomplete="off">
          </div>
        </div>
      </div>
    </div>

    <div class="form-group">
      <input type="text" id="url" name="url" autocomplete="off" placeholder="<?= translate('url', $i18n) ?>">
    </div>

    <div class="form-group">
      <div class="notes-editor">
        <div class="notes-toolbar">
          <button type="button" class="notes-toolbar-button" title="<?= translate('notes_bold', $i18n) ?>" onClick="applyNotesMarkdown('bold')">
            <i class="fa-solid fa-bold"></i>
          </button>
          <button type="button" class="notes-toolbar-button" title="<?= translate('notes_italic', $i18n) ?>" onClick="applyNotesMarkdown('italic')">
            <i class="fa-solid fa-italic"></i>
          </button>
          <button type="button" class="notes-toolbar-button" title="<?= translate('notes_list', $i18n) ?>" onClick="applyNotesMarkdown('list')">
            <i class="fa-solid fa-list-ul"></i>
          </button>
          <button type="button" class="notes-toolbar-button" title="<?= translate('notes_link', $i18n) ?>" onClick="applyNotesMarkdown('link')">
            <i class="fa-solid fa-link"></i>
          </button>
        </div>
        <textarea id="notes" name="notes" class="thin" autocomplete="off" placeholder="<?= translate('notes', $i18n) ?>"></textarea>
      </div>
    </div>

    <div class="form-group">
      <div class="inline grow">
        <input type="checkbox" id="inactive" name="inactive" onchange="toggleReplacementSub()">
        <label for="inactive" class="grow"><?= translate('inactive', $i18n) ?></label>
      </div>
    </div>

    <?php
    $orderedSubscriptions = $subscriptions;
    usort($orderedSubscriptions, function ($a, $b) {
      return strnatcmp(strtolower($a['name']), strtolower($b['name']));
    });
    ?>

    <div class="form-group hide" id="replacement_subscritpion">
      <label for="replacement_subscription_id"><?= translate('replaced_with', $i18n) ?>:</label>
      <select id="replacement_subscription_id" name="replacement_subscription_id">
        <option value="0"><?= translate('none', $i18n) ?></option>
        <?php
        foreach ($orderedSubscriptions as $sub) {
          if ($sub['inactive'] == 0) {
            ?>
            <option value="<?= htmlspecialchars($sub['id']) ?>"><?= htmlSafe($sub['name']) ?>
            </option>
            <?php
          }
        }
        ?>
      </select>
    </div>

    <div class="buttons">
      <input type="button" value="<?= translate('delete', $i18n) ?>" class="warning-button left thin" id="deletesub"
        style="display: none">
      <input type="button" value="<?= translate('cancel', $i18n) ?>" class="secondary-button thin"
        onClick="closeAddSubscription()">
      <input type="submit" value="<?= translate('save', $i18n) ?>" class="thin" id="save-button">
    </div>
  </form>
</section>

<?php require_once 'includes/subscription_details_popup.php'; ?>
<script src="scripts/subscriptions.js?<?= $version ?>"></script>
<?php
if (isset($_GET['add'])) {
  ?>
  <script>
    addSubscription();
  </script>
  <?php
}

require_once 'includes/footer.php';
?>
