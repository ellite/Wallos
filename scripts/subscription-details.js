let currentDetailsId = null;

function showSubscriptionDetails(event, id) {
  const card = document.querySelector(`.subscription:not(.income-card)[data-id="${id}"]`);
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
        renderSubscriptionDetails(data, false);
      }
    })
    .catch((error) => {
      console.log(error);
      showErrorMessage(translate('failed_to_load_subscription'));
    });
}

function showIncomeDetails(event, id) {
  const card = document.querySelector(`.subscription.income-card[data-id="${id}"]`);
  if (card && card.classList.contains('flipped')) {
    card.classList.remove('flipped');
    return;
  }
  const url = `endpoints/income/get.php?id=${id}`;
  fetch(url)
    .then((response) => {
      if (response.ok) {
        return response.json();
      }
      showErrorMessage(translate('failed_to_load_income'));
    })
    .then((data) => {
      if (!data || data.error || data === "Error") {
        showErrorMessage(translate('failed_to_load_income'));
      } else {
        renderSubscriptionDetails(data, true);
      }
    })
    .catch((error) => {
      console.log(error);
      showErrorMessage(translate('failed_to_load_income'));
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

function detailsProgressPercentage(subscription) {
  const cycleDays = { 1: 1, 2: 7, 3: 30, 4: 365 }[subscription.cycle];
  if (!cycleDays) {
    return null;
  }
  const totalDays = cycleDays * subscription.frequency;
  const nextPayment = new Date(subscription.next_payment + "T00:00:00");
  if (isNaN(nextPayment)) {
    return null;
  }
  const daysUntil = (nextPayment - new Date()) / 86400000;
  const progress = ((totalDays - daysUntil) / totalDays) * 100;
  return Math.min(100, Math.max(0, Math.floor(progress)));
}

function detailsIsPaidThisCycle(subscription) {
  if (!subscription.paid_at || Number(subscription.cycle) === 5) {
    return false;
  }
  const cycleDays = { 1: 1, 2: 7, 3: 30, 4: 365 }[subscription.cycle];
  if (!cycleDays) {
    return false;
  }
  const totalDays = cycleDays * subscription.frequency;
  const paidDate = new Date(subscription.paid_at + "T00:00:00");
  const nextPayment = new Date(subscription.next_payment + "T00:00:00");
  const today = new Date(new Date().toISOString().split("T")[0] + "T00:00:00");

  if (today > nextPayment) {
    const cycleEnd = new Date(nextPayment.getTime() + totalDays * 86400000);
    return paidDate >= nextPayment && paidDate <= cycleEnd;
  }

  const daysUntil = Math.ceil((nextPayment - today) / 86400000);
  const cyclesBack = Math.max(1, Math.ceil(daysUntil / totalDays));
  const cycleStart = new Date(nextPayment.getTime() - cyclesBack * totalDays * 86400000);
  return paidDate >= cycleStart && paidDate <= nextPayment;
}

function detailsIsIncomeReceived(income) {
  if (typeof income.received_this_cycle === 'boolean') {
    return income.received_this_cycle;
  }
  if (Number(income.cycle) === 5) {
    if (income.paid_at) return true;
    if (Number(income.auto_renew) === 1 && income.next_payment) {
      const todayStr = new Date().toISOString().split("T")[0];
      return income.next_payment <= todayStr;
    }
    return false;
  }
  return detailsIsPaidThisCycle(income);
}

function detailsAddChip(container, text, style) {
  const chip = document.createElement('span');
  chip.className = 'details-chip' + (style ? ' ' + style : '');
  chip.textContent = text;
  container.appendChild(chip);
}

function renderSubscriptionDetails(subscription, isIncome = false) {
  const lookups = window.subscriptionLookups;
  const strings = lookups.i18n;
  currentDetailsId = subscription.id;

  const logoContainer = document.querySelector('#details-logo');
  logoContainer.innerHTML = "";
  if (subscription.logo) {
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

  if (isIncome) {
    const received = !subscription.inactive && detailsIsIncomeReceived(subscription);
    if (!subscription.inactive) {
      detailsAddChip(chips, received ? (strings.received || 'Received') : (strings.pending_confirmation || 'Expected'), received ? 'ok' : 'manual');
    }
    if (isOneTime) {
      detailsAddChip(chips, strings.one_time, 'muted');
      detailsAddChip(
        chips,
        Number(subscription.auto_renew) === 1 ? (strings.auto_credit_on_date || strings.automatic) : (strings.manual_confirmation || strings.manual_renewal),
        Number(subscription.auto_renew) === 1 ? 'ok' : 'manual'
      );
    } else if (Number(subscription.auto_renew) === 1) {
      detailsAddChip(chips, strings.automatic, 'ok');
    } else {
      detailsAddChip(chips, strings.manual_renewal, 'manual');
    }
  } else {
    if (!isOneTime && !subscription.inactive && detailsIsPaidThisCycle(subscription)) {
      detailsAddChip(chips, strings.paid || 'Paid', 'ok');
    }
    if (isOneTime) {
      detailsAddChip(chips, strings.one_time, 'muted');
    } else if (Number(subscription.auto_renew) === 1) {
      detailsAddChip(chips, strings.automatic, 'ok');
    } else {
      detailsAddChip(chips, strings.manual_renewal, 'manual');
    }
  }

  const priceEl = document.querySelector('#details-price');
  priceEl.classList.toggle('income-price', isIncome);
  priceEl.textContent = (isIncome ? '+' : '') + detailsFormatPrice(subscription.price, subscription.currency_id);
  document.querySelector('#details-billing-cycle').textContent = isOneTime ? "" : detailsBillingCycleText(subscription.cycle, subscription.frequency);

  const progressTrack = document.querySelector('#details-progress-track');
  const progressBar = document.querySelector('#details-progress');
  const progress = detailsProgressPercentage(subscription);
  if (progress === null || subscription.inactive) {
    progressTrack.classList.add('hide');
  } else {
    progressTrack.classList.remove('hide');
    progressBar.classList.toggle('income-progress', isIncome);
    progressBar.style.width = progress + "%";
  }

  const nextPaymentLabel = document.querySelector('#details-next-payment-label');
  if (nextPaymentLabel) {
    if (isIncome) {
      nextPaymentLabel.textContent = isOneTime
        ? (strings.income_date_label || strings.next_payment_label)
        : (strings.next_income_label || strings.next_payment_label);
    } else {
      nextPaymentLabel.textContent = strings.next_payment_label || '';
    }
  }
  const payerLabel = document.querySelector('#details-payer-label');
  if (payerLabel) {
    payerLabel.textContent = isIncome ? (strings.received_by_label || strings.paid_by_label) : (strings.paid_by_label || '');
  }
  const pmLabel = document.querySelector('#details-payment-method-label');
  if (pmLabel) {
    pmLabel.textContent = isIncome ? (strings.payout_method_label || strings.payment_method_label) : (strings.payment_method_label || '');
  }
  const cancelLabel = document.querySelector('#details-cancellation-label');
  if (cancelLabel) {
    cancelLabel.textContent = isIncome ? (strings.end_date_notification || strings.cancellation_notification) : (strings.cancellation_notification || '');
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
  const replacementMap = isIncome ? (lookups.incomeNames || {}) : lookups.subscriptionNames;
  const replacementId = isIncome ? (subscription.replacement_income_id || subscription.replacement_subscription_id) : subscription.replacement_subscription_id;
  const replacementName = replacementId ? replacementMap[replacementId] : null;
  if (replacementName) {
    replacementItem.classList.remove('hide');
    document.querySelector('#details-replacement').textContent = replacementName;
  } else {
    replacementItem.classList.add('hide');
  }

  const notesItem = document.querySelector('#details-notes-item');
  if (subscription.notes) {
    notesItem.classList.remove('hide');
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

  const renewIncomeButton = document.querySelector('#details-renew-income-button');
  const markPaidButton = document.querySelector('#details-mark-paid-button');
  const unmarkPaidButton = document.querySelector('#details-unmark-paid-button');

  if (isIncome) {
    const canToggleReceived = !subscription.inactive;
    const received = detailsIsIncomeReceived(subscription);
    const canRenewManualIncome = !isOneTime && !subscription.auto_renew && !subscription.inactive;

    if (renewIncomeButton) {
      if (canRenewManualIncome) {
        renewIncomeButton.classList.remove('hide');
        renewIncomeButton.onclick = function (e) {
          renewIncomeAction(e, subscription.id);
          closeSubscriptionDetails();
        };
      } else {
        renewIncomeButton.classList.add('hide');
      }
    }

    markPaidButton.title = strings.mark_as_received || '';
    markPaidButton.setAttribute('aria-label', strings.mark_as_received || '');
    unmarkPaidButton.title = strings.mark_as_unreceived || '';
    unmarkPaidButton.setAttribute('aria-label', strings.mark_as_unreceived || '');

    if (canToggleReceived && !received) {
      markPaidButton.classList.remove('hide');
      markPaidButton.onclick = function (e) {
        markIncomeReceived(e, subscription.id);
        closeSubscriptionDetails();
      };
    } else {
      markPaidButton.classList.add('hide');
    }

    if (canToggleReceived && received) {
      unmarkPaidButton.classList.remove('hide');
      unmarkPaidButton.onclick = function (e) {
        unmarkIncomeReceived(e, subscription.id);
        closeSubscriptionDetails();
      };
    } else {
      unmarkPaidButton.classList.add('hide');
    }

    document.querySelector('#details-export-button').onclick = function () {
      exportIncomeCalendar(subscription.id);
    };
  } else {
    if (renewIncomeButton) {
      renewIncomeButton.classList.add('hide');
    }
    const canTogglePaid = !isOneTime && !subscription.inactive;
    const paidThisCycle = detailsIsPaidThisCycle(subscription);
    markPaidButton.title = strings.mark_as_paid || '';
    markPaidButton.setAttribute('aria-label', strings.mark_as_paid || '');
    unmarkPaidButton.title = strings.mark_as_unpaid || '';
    unmarkPaidButton.setAttribute('aria-label', strings.mark_as_unpaid || '');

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
  }

  document.querySelector('#subscription-details').classList.add('is-open');
  document.querySelector('#details-backdrop').classList.add('is-open');
  document.body.classList.add('details-open');
}

function closeSubscriptionDetails() {
  currentDetailsId = null;
  document.querySelector('#subscription-details').classList.remove('is-open');
  document.querySelector('#details-backdrop').classList.remove('is-open');
  document.body.classList.remove('details-open');
}

document.addEventListener('DOMContentLoaded', function () {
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

function downloadIcsResponse(endpoint, id) {
  fetch(endpoint, {
    method: 'POST',
    body: JSON.stringify({ id: id }),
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

function exportCalendar(subscriptionId) {
  downloadIcsResponse('endpoints/subscription/exportcalendar.php', subscriptionId);
}

function exportIncomeCalendar(incomeId) {
  downloadIcsResponse('endpoints/income/exportcalendar.php', incomeId);
}
