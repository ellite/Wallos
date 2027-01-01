let currentDetailsId = null;

function showSubscriptionDetails(event, id) {
  const card = document.querySelector(`.subscription[data-id="${id}"]`);
  if (card && card.classList.contains('flipped')) {
    card.classList.remove('flipped');
    return;
  }
  const url = `endpoints/subscription/get.php?id=${id}`;
  fetch(url)
    .then((response) => {
      if (response.ok) {
        return response.json();
      }
      showErrorMessage(translate('failed_to_load_subscription'));
    })
    .then((data) => {
      if (!data || data.error || data === "Error") {
        showErrorMessage(translate('failed_to_load_subscription'));
      } else {
        renderSubscriptionDetails(data);
      }
    })
    .catch((error) => {
      console.log(error);
      showErrorMessage(translate('failed_to_load_subscription'));
    });
}

// Wallos language codes (zh_cn, pt_br, sr_lat) are not BCP 47 tags, which Intl rejects
function detailsLocale() {
  return (window.lang || 'en').replace('sr_lat', 'sr-Latn').replace(/_/g, '-');
}

function detailsFormatPrice(price, currencyId) {
  const lookups = window.subscriptionLookups;
  const currency = lookups.currencies[currencyId];
  const value = Number(price);
  if (currency && currency.code) {
    try {
      return new Intl.NumberFormat(detailsLocale(), { style: 'currency', currency: currency.code }).format(value);
    } catch (e) { /* unknown currency code, fall through */ }
  }
  // Symbols are stored as HTML entities (e.g. &yen;) and the result is set via textContent
  const decoder = document.createElement('textarea');
  decoder.innerHTML = currency ? (currency.symbol || currency.code || '') : '';
  return `${decoder.value}${value.toFixed(2)}`;
}

function detailsFormatDate(dateString) {
  if (!dateString) {
    return "";
  }
  const date = new Date(dateString + "T00:00:00");
  if (isNaN(date)) {
    return dateString;
  }
  try {
    return date.toLocaleDateString(detailsLocale(), { day: 'numeric', month: 'short', year: 'numeric' });
  } catch (e) {
    return date.toLocaleDateString('en', { day: 'numeric', month: 'short', year: 'numeric' });
  }
}

function detailsBillingCycleText(cycle, frequency) {
  const units = window.subscriptionLookups.cycles[cycle];
  if (!units) {
    return "";
  }
  return Number(frequency) === 1 || Number(cycle) === 5 ? units.one : `${frequency} ${units.many}`;
}

// Same rules as wallos_shift_cycles() and wallos_billing_period() in
// includes/payment_schedule.php.
function detailsShiftCycles(subscription, cycles) {
  const [year, month, day] = subscription.next_payment.split("-").map(Number);
  const cycle = Number(subscription.cycle);
  const step = cycles * Number(subscription.frequency);
  if (cycle === 1 || cycle === 2) {
    return new Date(year, month - 1, day + step * (cycle === 2 ? 7 : 1));
  }

  const lastDay = (y, m) => new Date(y, m + 1, 0).getDate();
  const anchorDay = Number((subscription.anchor_date || "").slice(8, 10));
  const billingDay = anchorDay && Math.min(anchorDay, lastDay(year, month - 1)) === day ? anchorDay : day;
  const target = month - 1 + step * (cycle === 4 ? 12 : 1);
  return new Date(year, target, Math.min(billingDay, lastDay(year, target)));
}

function detailsBillingPeriod(subscription, today) {
  const cycle = Number(subscription.cycle);
  if (!(cycle >= 1 && cycle <= 4) || !(Number(subscription.frequency) >= 1)
    || !/^\d{4}-\d{2}-\d{2}$/.test(subscription.next_payment || "")) {
    return null; // one-time purchase or unusable schedule
  }
  const next = detailsShiftCycles(subscription, 0);
  let back = 1;
  while (today <= next && back < 10000 && detailsShiftCycles(subscription, -back) > today) {
    back++;
  }
  return { next, start: detailsShiftCycles(subscription, -back), end: detailsShiftCycles(subscription, 1 - back) };
}

function detailsToday() {
  const now = new Date();
  return new Date(now.getFullYear(), now.getMonth(), now.getDate());
}

function detailsProgressPercentage(subscription) {
  const today = detailsToday();
  const period = detailsBillingPeriod(subscription, today);
  if (!period) {
    return null;
  }
  // Rounded, so a daylight saving change does not cost a day.
  const days = (from, to) => Math.round((to - from) / 86400000);
  const progress = Math.floor(days(period.start, today) / Math.max(1, days(period.start, period.end)) * 100);
  return Math.min(100, Math.max(0, progress));
}

function detailsIsPaidThisCycle(subscription) {
  const today = detailsToday();
  const period = subscription.paid_at ? detailsBillingPeriod(subscription, today) : null;
  if (!period) {
    return false;
  }
  const paidDate = new Date(subscription.paid_at + "T00:00:00");
  if (today > period.next) {
    return paidDate >= period.next && paidDate <= detailsShiftCycles(subscription, 1);
  }
  return paidDate >= period.start && paidDate <= period.next;
}

function detailsAddChip(container, text, style) {
  const chip = document.createElement('span');
  chip.className = 'details-chip' + (style ? ' ' + style : '');
  chip.textContent = text;
  container.appendChild(chip);
}

function renderSubscriptionDetails(subscription) {
  const lookups = window.subscriptionLookups;
  const strings = lookups.i18n;
  currentDetailsId = subscription.id;

  const logoContainer = document.querySelector('#details-logo');
  logoContainer.innerHTML = "";
  if (subscription.logo) {
    // When a themed variant exists, render both images; CSS (see
    // .logo-theme-original/.logo-theme-variant in styles.css) shows only the
    // one matching the current theme, so it updates instantly even if the
    // user toggles theme while the popup is open.
    if (subscription.logo_text_color && subscription.logo_variant) {
      const nativeTheme = subscription.logo_text_color === 'dark' ? 'light' : 'dark';

      const original = document.createElement('img');
      original.src = "images/uploads/logos/" + subscription.logo;
      original.alt = "";
      original.className = "logo-theme-original";
      original.dataset.nativeTheme = nativeTheme;
      logoContainer.appendChild(original);

      const variant = document.createElement('img');
      variant.src = "images/uploads/logos/" + subscription.logo_variant;
      variant.alt = "";
      variant.className = "logo-theme-variant";
      variant.dataset.nativeTheme = nativeTheme;
      logoContainer.appendChild(variant);
    } else {
      const img = document.createElement('img');
      img.src = "images/uploads/logos/" + subscription.logo;
      img.alt = "";
      logoContainer.appendChild(img);
    }
  } else {
    const fallback = document.createElement('span');
    fallback.className = 'details-logo-fallback';
    fallback.textContent = (subscription.name || "?").charAt(0).toUpperCase();
    logoContainer.appendChild(fallback);
  }

  document.querySelector('#details-name').textContent = subscription.name;

  const chips = document.querySelector('#details-chips');
  chips.innerHTML = "";
  const isOneTime = Number(subscription.cycle) === 5;
  if (subscription.inactive) {
    detailsAddChip(chips, strings.inactive, 'warn');
  }
  if (!isOneTime && !subscription.inactive && detailsIsPaidThisCycle(subscription)) {
    detailsAddChip(chips, strings.paid || 'Paid', 'ok');
  }
  if (Number(subscription.has_variable_price) === 1 && strings.variable_price) {
    detailsAddChip(chips, strings.variable_price, 'muted');
  }
  if (isOneTime) {
    detailsAddChip(chips, strings.one_time, 'muted');
  } else if (Number(subscription.auto_renew) === 1) {
    detailsAddChip(chips, strings.automatic, 'ok');
  } else {
    detailsAddChip(chips, strings.manual_renewal, 'manual');
  }

  const shownPrice = subscription.effective_price !== undefined && subscription.effective_price !== null
    ? subscription.effective_price
    : subscription.price;
  document.querySelector('#details-price').textContent = detailsFormatPrice(shownPrice, subscription.currency_id);
  document.querySelector('#details-billing-cycle').textContent = isOneTime ? "" : detailsBillingCycleText(subscription.cycle, subscription.frequency);

  const progressTrack = document.querySelector('#details-progress-track');
  const progress = detailsProgressPercentage(subscription);
  if (progress === null || subscription.inactive) {
    progressTrack.classList.add('hide');
  } else {
    progressTrack.classList.remove('hide');
    document.querySelector('#details-progress').style.width = progress + "%";
  }

  document.querySelector('#details-next-payment').textContent = detailsFormatDate(subscription.next_payment);
  document.querySelector('#details-start-date').textContent = detailsFormatDate(subscription.start_date) || strings.none;
  const categoryIds = subscription.category_ids && subscription.category_ids.length > 0 ? subscription.category_ids : [subscription.category_id];
  document.querySelector('#details-category').textContent = categoryIds.map(id => lookups.categories[id]).filter(Boolean).join(', ') || strings.none;

  const folder = lookups.folders ? lookups.folders[subscription.folder_id] : null;
  const folderItem = document.querySelector('#details-folder-item');
  if (folder) {
    folderItem.classList.remove('hide');
    const folderValue = document.querySelector('#details-folder');
    folderValue.innerHTML = "";
    const folderDot = document.createElement('span');
    folderDot.className = 'folder-filter-dot';
    folderDot.style.backgroundColor = folder.color;
    folderValue.appendChild(folderDot);
    folderValue.appendChild(document.createTextNode(folder.name));
  } else {
    folderItem.classList.add('hide');
  }
  const payerIds = subscription.payer_user_ids && subscription.payer_user_ids.length > 0 ? subscription.payer_user_ids : [subscription.payer_user_id];
  document.querySelector('#details-payer').textContent = payerIds.map(id => lookups.members[id]).filter(Boolean).join(', ') || strings.none;

  const paymentMethod = lookups.paymentMethods[subscription.payment_method_id];
  const paymentIcon = document.querySelector('#details-payment-icon');
  if (paymentMethod) {
    paymentIcon.src = paymentMethod.icon;
    paymentIcon.classList.remove('hide');
    document.querySelector('#details-payment-name').textContent = paymentMethod.name;
  } else {
    paymentIcon.classList.add('hide');
    document.querySelector('#details-payment-name').textContent = strings.none;
  }

  let notificationsText = subscription.notify ? strings.enabled : strings.disabled;
  if (subscription.notify && subscription.notify_days_before >= 0) {
    const days = Number(subscription.notify_days_before);
    if (days === 0) {
      notificationsText += ` · ${strings.on_due_date}`;
    } else if (days === 1) {
      notificationsText += ` · 1 ${strings.day_before}`;
    } else {
      notificationsText += ` · ${days} ${strings.days_before}`;
    }
  }
  document.querySelector('#details-notifications').textContent = notificationsText;

  const cancellationItem = document.querySelector('#details-cancellation-item');
  if (subscription.cancellation_date) {
    cancellationItem.classList.remove('hide');
    document.querySelector('#details-cancellation').textContent = detailsFormatDate(subscription.cancellation_date);
  } else {
    cancellationItem.classList.add('hide');
  }

  const replacementItem = document.querySelector('#details-replacement-item');
  const replacementName = subscription.replacement_subscription_id ? lookups.subscriptionNames[subscription.replacement_subscription_id] : null;
  if (replacementName) {
    replacementItem.classList.remove('hide');
    document.querySelector('#details-replacement').textContent = replacementName;
  } else {
    replacementItem.classList.add('hide');
  }

  const notesItem = document.querySelector('#details-notes-item');
  if (subscription.notes) {
    notesItem.classList.remove('hide');
    // notes_html is rendered server-side through render_notes_markdown()
    // (Parsedown safe mode) - never raw user text.
    document.querySelector('#details-notes').innerHTML = subscription.notes_html;
  } else {
    notesItem.classList.add('hide');
  }

  const urlButton = document.querySelector('#details-url-button');
  if (subscription.url) {
    urlButton.classList.remove('hide');
    urlButton.href = /^https?:\/\//.test(subscription.url) ? subscription.url : "https://" + subscription.url;
  } else {
    urlButton.classList.add('hide');
  }

  const markPaidButton = document.querySelector('#details-mark-paid-button');
  const unmarkPaidButton = document.querySelector('#details-unmark-paid-button');
  const canTogglePaid = !isOneTime && !subscription.inactive;
  const paidThisCycle = detailsIsPaidThisCycle(subscription);

  if (canTogglePaid && !paidThisCycle) {
    markPaidButton.classList.remove('hide');
    markPaidButton.onclick = function (e) {
      markAsPaid(e, subscription.id);
      closeSubscriptionDetails();
    };
  } else {
    markPaidButton.classList.add('hide');
  }

  if (canTogglePaid && paidThisCycle) {
    unmarkPaidButton.classList.remove('hide');
    unmarkPaidButton.onclick = function (e) {
      unmarkPaid(e, subscription.id);
      closeSubscriptionDetails();
    };
  } else {
    unmarkPaidButton.classList.add('hide');
  }

  document.querySelector('#details-export-button').onclick = function () {
    exportCalendar(subscription.id);
  };

  document.querySelector('#subscription-details').classList.add('is-open');
  document.querySelector('#details-backdrop').classList.add('is-open');
  document.body.classList.add('details-open');
}

function editFromDetails(event) {
  const id = currentDetailsId;
  if (typeof openEditSubscription === 'function') {
    closeSubscriptionDetails();
    openEditSubscription(event, id);
  } else {
    window.location.href = `subscriptions.php#edit-${id}`;
  }
}

function closeSubscriptionDetails() {
  currentDetailsId = null;
  document.querySelector('#subscription-details').classList.remove('is-open');
  document.querySelector('#details-backdrop').classList.remove('is-open');
  document.body.classList.remove('details-open');
}

document.addEventListener('DOMContentLoaded', function (event) {
  const edit = /^#edit-([1-9][0-9]*)$/.exec(window.location.hash);
  if (edit && typeof openEditSubscription === 'function') {
    window.history.replaceState(window.history.state, '', window.location.pathname + window.location.search);
    openEditSubscription(event, Number(edit[1]));
  }

  const detailsModal = document.querySelector('#subscription-details');
  if (!detailsModal) {
    return;
  }

  document.addEventListener('keydown', function (event) {
    if (event.key === 'Escape' && detailsModal.classList.contains('is-open')) {
      closeSubscriptionDetails();
    }
  });
});

function decodeHtmlEntities(str) {
  const txt = document.createElement('textarea');
  txt.innerHTML = str;
  return txt.value;
}

function exportCalendar(subscriptionId) {
  fetch('endpoints/subscription/exportcalendar.php', {
    method: 'POST',
    body: JSON.stringify({ id: subscriptionId }),
    headers: {
      'Content-Type': 'application/json',
      'X-CSRF-Token': window.csrfToken,
    }
  })
    .then(response => response.json())
    .then(data => {
      if (data.success && data.ics) {
        const blob = new Blob([data.ics], { type: 'text/calendar' });
        const url = window.URL.createObjectURL(blob);
        const a = document.createElement('a');
        a.href = url;
        // Use the subscription name for the file name, replacing any characters that are invalid in file names
        a.download = `${decodeHtmlEntities(data.name).replace(/[\/\\:*?"<>|]/g, '_').toLowerCase()}.ics`;
        document.body.appendChild(a);
        a.click();
        window.URL.revokeObjectURL(url);
      } else {
        showErrorMessage(data.message);
      }
    })
    .catch(error => console.error('Error:', error));
}
