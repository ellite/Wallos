<?php

require_once 'includes/header.php';
require_once 'includes/getdbkeys.php';
require_once 'includes/logo_theme_variant.php';

include_once 'includes/list_incomes.php';
require_once 'includes/income_payers.php';
require_once 'includes/income_categories.php';

$sort = "next_payment";
if (isset($_COOKIE['incomeSortOrder']) && $_COOKIE['incomeSortOrder'] != "") {
  $sort = $_COOKIE['incomeSortOrder'];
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

$params = [];
$sql = "SELECT * FROM incomes WHERE user_id = :userId";

if (isset($_GET['member'])) {
  $memberIds = explode(',', $_GET['member']);
  $sql .= " AND " . incomePayerFilterCondition($memberIds, $params);
}

if (isset($_GET['category'])) {
  $categoryIds = explode(',', $_GET['category']);
  $sql .= " AND " . incomeCategoryFilterCondition($categoryIds, $params);
}

if (isset($_GET['folder'])) {
  $folderIds = explode(',', $_GET['folder']);
  $placeholders = array_map(fn($key) => ":folder{$key}", array_keys($folderIds));
  $sql .= " AND folder_id IN (" . implode(',', $placeholders) . ")";
  foreach ($folderIds as $key => $folderId) {
    $params[":folder{$key}"] = $folderId;
  }
}

if (isset($_GET['payment'])) {
  $paymentIds = explode(',', $_GET['payment']);
  $placeholders = array_map(fn($key) => ":payment{$key}", array_keys($paymentIds));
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
foreach ($params as $key => $value) {
  $stmt->bindValue($key, $value, SQLITE3_INTEGER);
}

$result = $stmt->execute();
$incomes = [];
if ($result) {
  while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
    $incomes[] = $row;
  }
}

// Reset filter counts for the income page so only income usage is counted in filter menus
foreach ($members as $mid => $_) {
  $members[$mid]['count'] = 0;
}
foreach ($categories as $cid => $_) {
  $categories[$cid]['count'] = 0;
}
foreach ($payment_methods as $pid => $_) {
  $payment_methods[$pid]['count'] = 0;
}

$payersByIncome = getPayersByIncome($db, $incomes);
$categoriesByIncome = getCategoriesByIncome($db, $incomes);

foreach ($incomes as $income) {
  foreach ($payersByIncome[$income['id']] ?? [] as $memberId) {
    if (isset($members[$memberId])) {
      $members[$memberId]['count']++;
    }
  }
  foreach ($categoriesByIncome[$income['id']] ?? [] as $categoryId) {
    if (isset($categories[$categoryId])) {
      $categories[$categoryId]['count']++;
    }
  }
  $paymentMethodId = $income['payment_method_id'];
  if (isset($payment_methods[$paymentMethodId ?? ""])) {
    $payment_methods[$paymentMethodId ?? ""]['count']++;
  }
}

if ($sortOrder == "category_id") {
  usort($incomes, function ($a, $b) use ($categories) {
    return ($categories[$a['category_id'] ?? ""]['order'] ?? PHP_INT_MAX) <=> ($categories[$b['category_id'] ?? ""]['order'] ?? PHP_INT_MAX);
  });
}

if ($sortOrder == "payment_method_id") {
  usort($incomes, function ($a, $b) use ($payment_methods) {
    return ($payment_methods[$a['payment_method_id'] ?? ""]['order'] ?? PHP_INT_MAX) <=> ($payment_methods[$b['payment_method_id'] ?? ""]['order'] ?? PHP_INT_MAX);
  });
}

$folderStats = calculateIncomeFolderStats($db, $userId, $folders, $mainCurrencyId);
$headerClass = count($incomes) > 0 ? "main-actions" : "main-actions hidden";
$incomesView = (isset($_COOKIE['incomesView']) && $_COOKIE['incomesView'] === 'grid') ? 'grid' : 'list';
$incomeFilterMode = true;
$subscriptions = [];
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
      <button class="button" onClick="addIncome()">
        <i class="fa-solid fa-circle-plus"></i>
        <?= translate('new_income', $i18n) ?>
      </button>
    </div>
    <div class="top-actions">
      <button class="button secondary-button mobile-search-toggle" id="mobile-search-toggle"
        title="<?= translate('search', $i18n) ?>" onClick="toggleMobileSearch()">
        <i class="fa-solid fa-magnifying-glass"></i>
      </button>
      <div class="search">
        <input type="text" autocomplete="off" name="search" id="search" placeholder="<?= translate('search', $i18n) ?>"
          onkeyup="searchIncomes()" />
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
        <button type="button" class="view-toggle-button<?= $incomesView === 'list' ? ' selected' : '' ?>"
          id="view-list-button" title="<?= translate('list_view', $i18n) ?>" onClick="setIncomesView('list')">
          <i class="fa-solid fa-list"></i>
        </button>
        <button type="button" class="view-toggle-button<?= $incomesView === 'grid' ? ' selected' : '' ?>"
          id="view-grid-button" title="<?= translate('grid_view', $i18n) ?>" onClick="setIncomesView('grid')">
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
      <option value="set_payment_method"><?= translate('set_payout_method', $i18n) ?></option>
      <option value="delete"><?= translate('delete', $i18n) ?></option>
    </select>
    <select id="bulk-notify-days" hidden>
      <option value="-1"><?= translate('default_value_from_settings', $i18n) ?></option>
      <option value="0"><?= translate('on_due_date', $i18n) ?></option>
      <option value="1">1 <?= translate('day_before', $i18n) ?></option>
      <?php for ($i = 2; $i <= 180; $i++) { ?>
        <option value="<?= $i ?>"><?= $i ?> <?= translate('days_before', $i18n) ?></option>
      <?php } ?>
    </select>
    <select id="bulk-category" hidden>
      <?php foreach ($categories as $category) { ?>
        <option value="<?= $category['id'] ?>"><?= htmlSafe($category['name']) ?></option>
      <?php } ?>
    </select>
    <select id="bulk-payment-method" hidden>
      <?php foreach ($payment_methods as $payment) { ?>
        <option value="<?= $payment['id'] ?>"><?= htmlSafe($payment['name']) ?></option>
      <?php } ?>
    </select>
    <button class="button mobile-grow" id="bulk-apply" onClick="applyBulkAction()" disabled><?= translate('apply', $i18n) ?></button>
    <button class="button secondary-button mobile-grow" onClick="toggleBulkMode()"><?= translate('cancel', $i18n) ?></button>
  </div>

  <?php if (count($folders) > 0) { ?>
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
        $folderMonthlyTotal = $folderStats[$folder['id']]['monthly_total'] ?? 0;
        ?>
        <button type="button" class="folder-card income-folder-card<?= $selectedClass ?>" data-folderid="<?= $folder['id'] ?>"
          style="--folder-color: <?= htmlspecialchars($folder['color']) ?>">
          <span class="folder-card-header">
            <span class="folder-card-name"><?= htmlSafe($folder['name']) ?></span>
            <span class="folder-card-check"><i class="fa-solid fa-circle-check"></i></span>
          </span>
          <span class="folder-card-meta"><?= $folderStats[$folder['id']]['count'] ?? 0 ?> <?= translate('incomes', $i18n) ?></span>
          <span class="folder-card-total income-amount">
            +<?= formatPrice($folderMonthlyTotal, $currencies[$mainCurrencyId]['code'], $currencies) ?>
            <span class="folder-card-total-period">/ <?= translate('per_month', $i18n) ?></span>
          </span>
        </button>
        <?php
      }
      ?>
    </div>
  <?php } ?>

  <div class="subscriptions<?= $incomesView === 'grid' ? ' grid-view' : '' ?>" id="subscriptions">
    <?php
    $formatter = new IntlDateFormatter(
      'en',
      IntlDateFormatter::SHORT,
      IntlDateFormatter::NONE,
      null,
      null,
      'MMM d, yyyy'
    );

    $print = [];
    foreach ($incomes as $income) {
      if ($income['inactive'] == 1 && isset($settings['hideDisabledSubscriptions']) && $settings['hideDisabledSubscriptions'] === 'true') {
        continue;
      }
      $id = $income['id'];
      $cycle = $income['cycle'];
      $frequency = $income['frequency'];
      $paymentMethodId = $income['payment_method_id'];
      $currencyId = $income['currency_id'];

      $print[$id]['id'] = $id;
      $print[$id]['logo'] = $income['logo'] != "" ? "images/uploads/logos/" . $income['logo'] : "";
      $print[$id]['logo_text_color'] = $income['logo_text_color'] ?? null;
      $print[$id]['logo_variant'] = !empty($income['logo_variant']) ? "images/uploads/logos/" . $income['logo_variant'] : null;
      $print[$id]['name'] = $income['name'];
      $print[$id]['billing_cycle'] = getBillingCycle($cycle, $frequency, $i18n);
      $print[$id]['one_time'] = ($cycle == 5);
      $print[$id]['currency_code'] = $currencies[$currencyId]['code'];
      $print[$id]['auto_renew'] = $income['auto_renew'];
      $print[$id]['next_payment'] = $formatter->format(strtotime($income['next_payment']));
      $paymentIcon = $payment_methods[$paymentMethodId ?? ""]['icon'] ?? "";
      $paymentIconFolder = (strpos($paymentIcon, 'images/uploads/icons/') !== false) ? "" : "images/uploads/logos/";
      $print[$id]['payment_method_icon'] = $paymentIcon === "" ? "" : $paymentIconFolder . $paymentIcon;
      $print[$id]['payment_method_name'] = $payment_methods[$paymentMethodId ?? ""]['name'] ?? "";
      $print[$id]['payment_method_id'] = $paymentMethodId;
      $print[$id]['category_id'] = $income['category_id'];
      $print[$id]['category_ids'] = $categoriesByIncome[$id] ?? [];
      $print[$id]['folder_id'] = $income['folder_id'] ?? null;
      $print[$id]['payer_user_id'] = $income['payer_user_id'];
      $print[$id]['payer_user_ids'] = $payersByIncome[$id] ?? [];
      $print[$id]['price'] = floatval($income['price']);
      $print[$id]['sort_price'] = getSortPrice($income['price'], $currencyId, $mainCurrencyId, $cycle, $frequency, $settings, $db);
      $print[$id]['progress'] = getSubscriptionProgress($cycle, $frequency, $income['next_payment']);
      $print[$id]['inactive'] = $income['inactive'];
      $print[$id]['received_this_cycle'] = isIncomeReceived($income['paid_at'] ?? null, $cycle, $frequency, $income['next_payment'], $income['auto_renew'] ?? 1);
      $print[$id]['url'] = $income['url'];
      $print[$id]['notes'] = $income['notes'];
      $print[$id]['replacement_income_id'] = $income['replacement_income_id'];

      if (isset($settings['convertCurrency']) && $settings['convertCurrency'] === 'true' && $currencyId != $mainCurrencyId) {
        $print[$id]['price'] = getPriceConverted($print[$id]['price'], $currencyId, $db);
        $print[$id]['currency_code'] = $currencies[$mainCurrencyId]['code'];
      }
      if (isset($settings['showMonthlyPrice']) && $settings['showMonthlyPrice'] === 'true' && $cycle != 5) {
        $print[$id]['price'] = getPricePerMonth($cycle, $frequency, $print[$id]['price']);
      }
      if (isset($settings['showOriginalPrice']) && $settings['showOriginalPrice'] === 'true') {
        $print[$id]['original_price'] = floatval($income['price']);
        $print[$id]['original_currency_code'] = $currencies[$currencyId]['code'];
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
      printIncomes($print, $sort, $categories, $folders, $members, $i18n, $colorTheme, "", $settings['disabledToBottom'], $settings['mobileNavigation'], $settings['showSubscriptionProgress'], $currencies, $lang);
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

    if (count($incomes) == 0) {
      ?>
      <div class="empty-page">
        <img src="images/siteimages/empty.png" alt="<?= translate('empty_page', $i18n) ?>" />
        <p><?= translate('no_incomes_yet', $i18n) ?></p>
        <button class="button" onClick="addIncome()">
          <i class="fa-solid fa-circle-plus"></i>
          <?= translate('add_first_income', $i18n) ?>
        </button>
      </div>
      <?php
    }
    ?>
  </div>
</section>

<section class="subscription-form" id="subscription-form">
  <header>
    <h3 id="form-title"><?= translate('add_income', $i18n) ?></h3>
    <span class="fa-solid fa-xmark close-form" onClick="closeAddIncome()"></span>
  </header>
  <form action="endpoints/income/add.php" method="post" id="subs-form">

    <div class="form-group-inline">
      <input type="text" id="name" name="name" autocomplete="off"
        placeholder="<?= translate('income_name', $i18n) ?>"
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
        placeholder="<?= translate('income_amount', $i18n) ?>" required>
      <select id="currency" name="currency_id" placeholder="<?= translate('currency', $i18n) ?>">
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
      <div class="inline">
        <div class="split66">
          <label for="cycle"><?= translate('income_every', $i18n) ?></label>
          <div class="inline">
            <select id="frequency" name="frequency" placeholder="<?= translate('frequency', $i18n) ?>">
              <?php for ($i = 1; $i <= 366; $i++) { ?>
                <option value="<?= $i ?>"><?= $i ?></option>
              <?php } ?>
            </select>
            <select id="cycle" name="cycle" placeholder="Cycle">
              <?php foreach ($cycles as $cycle) { ?>
                <option value="<?= $cycle['id'] ?>" <?= $cycle['id'] == 3 ? "selected" : "" ?>>
                  <?= translate(strtolower($cycle['name']), $i18n) ?>
                </option>
              <?php } ?>
            </select>
          </div>
        </div>
        <div class="split33" id="auto-renew-group">
          <label id="auto-renew-title"
            data-recurring="<?= translate('auto_renewal', $i18n) ?>"
            data-onetime="<?= translate('confirmation', $i18n) ?>"><?= translate('auto_renewal', $i18n) ?></label>
          <div class="inline height50">
            <input type="checkbox" id="auto_renew" name="auto_renew" checked>
            <label for="auto_renew" id="auto-renew-label"
              data-recurring="<?= translate('automatically_renews', $i18n) ?>"
              data-onetime="<?= translate('auto_credit_on_date', $i18n) ?>"><?= translate('automatically_renews', $i18n) ?></label>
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
            <span id="next-payment-label-recurring"><?= translate('next_income_date', $i18n) ?></span>
            <span id="next-payment-label-onetime" style="display:none"><?= translate('income_date', $i18n) ?></span>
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
          <label for="payment_method"><?= translate('payout_method', $i18n) ?></label>
          <select id="payment_method" name="payment_method_id">
            <?php foreach ($payment_methods as $payment) { ?>
              <option value="<?= $payment['id'] ?>"><?= htmlSafe($payment['name']) ?></option>
            <?php } ?>
          </select>
        </div>
        <div class="split50">
          <label for="payer_user_toggle"><?= translate('received_by', $i18n) ?></label>
          <div class="multi-select" id="payer_user_select" data-placeholder="<?= translate('none', $i18n) ?>">
            <button type="button" class="multi-select-toggle" id="payer_user_toggle" aria-haspopup="listbox"
              aria-expanded="false" aria-controls="payer_user_options">
              <span class="multi-select-label"></span>
            </button>
            <ul class="multi-select-options" id="payer_user_options" role="listbox" aria-multiselectable="true"
              aria-labelledby="payer_user_toggle" tabindex="-1" hidden>
              <?php foreach ($members as $member) { ?>
                <li role="option" aria-selected="false" data-value="<?= $member['id'] ?>">
                  <span class="multi-select-check"></span>
                  <span class="multi-select-name"><?= htmlSafe($member['name']) ?></span>
                </li>
              <?php } ?>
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
          <?php foreach ($categories as $category) { ?>
            <li role="option" aria-selected="false" data-value="<?= $category['id'] ?>">
              <span class="multi-select-check"></span>
              <span class="multi-select-name"><?= htmlSafe($category['name']) ?></span>
            </li>
          <?php } ?>
        </ul>
        <input type="hidden" name="category_id" id="category" value="">
      </div>
    </div>

    <?php if (count($folders) > 0) { ?>
      <div class="form-group">
        <label for="folder"><?= translate('folder', $i18n) ?></label>
        <select id="folder" name="folder_id">
          <option value="0"><?= translate('no_folder', $i18n) ?></option>
          <?php foreach ($folders as $folder) { ?>
            <option value="<?= $folder['id'] ?>"><?= htmlSafe($folder['name']) ?></option>
          <?php } ?>
        </select>
      </div>
    <?php } ?>

    <div class="form-group-inline grow" id="notifications-group">
      <input type="checkbox" id="notifications" name="notifications" onchange="toggleNotificationDays()">
      <label for="notifications" class="grow"><?= translate('enable_income_notifications', $i18n) ?></label>
    </div>

    <div class="form-group" id="notify-days-cancellation-group">
      <div class="inline">
        <div class="split66 mobile-split-50" id="notify-days-field">
          <label for="notify_days_before"><?= translate('notify_me', $i18n) ?></label>
          <select id="notify_days_before" name="notify_days_before" disabled>
            <option value="-1"><?= translate('default_value_from_settings', $i18n) ?></option>
            <option value="0"><?= translate('on_due_date', $i18n) ?></option>
            <option value="1">1 <?= translate('day_before', $i18n) ?></option>
            <?php for ($i = 2; $i <= 180; $i++) { ?>
              <option value="<?= $i ?>"><?= $i ?> <?= translate('days_before', $i18n) ?></option>
            <?php } ?>
          </select>
        </div>
        <div class="split33 mobile-split-50" id="cancellation-date-field">
          <label for="cancellation_date"><?= translate('end_date_notification', $i18n) ?></label>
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
        <input type="checkbox" id="inactive" name="inactive" onchange="toggleReplacementIncome()">
        <label for="inactive" class="grow"><?= translate('disable_income', $i18n) ?></label>
      </div>
    </div>

    <?php
    $orderedIncomes = $incomes;
    usort($orderedIncomes, fn($a, $b) => strnatcmp(strtolower($a['name']), strtolower($b['name'])));
    ?>

    <div class="form-group hide" id="replacement_subscritpion">
      <label for="replacement_income_id"><?= translate('replaced_with', $i18n) ?>:</label>
      <select id="replacement_income_id" name="replacement_income_id">
        <option value="0"><?= translate('none', $i18n) ?></option>
        <?php foreach ($orderedIncomes as $inc) {
          if ($inc['inactive'] == 0) { ?>
            <option value="<?= htmlspecialchars($inc['id']) ?>"><?= htmlspecialchars($inc['name']) ?></option>
          <?php }
        } ?>
      </select>
    </div>

    <div class="buttons">
      <input type="button" value="<?= translate('delete', $i18n) ?>" class="warning-button left thin" id="deletesub"
        style="display: none">
      <input type="button" value="<?= translate('cancel', $i18n) ?>" class="secondary-button thin"
        onClick="closeAddIncome()">
      <input type="submit" value="<?= translate('save', $i18n) ?>" class="thin" id="save-button">
    </div>
  </form>
</section>

<?php require_once 'includes/subscription_details_popup.php'; ?>
<script src="scripts/income.js?<?= $version ?>"></script>
<?php
if (isset($_GET['add'])) {
  ?>
  <script>
    addIncome();
  </script>
  <?php
}

require_once 'includes/footer.php';
?>
