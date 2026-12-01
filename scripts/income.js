let isSortOptionsOpen = false;
let scrollTopBeforeOpening = 0;
const shouldScroll = window.innerWidth <= 768;

function toggleSortOptions() {
  const sortOptions = document.querySelector("#sort-options");
  sortOptions.classList.toggle("is-open");
  isSortOptionsOpen = !isSortOptionsOpen;
}

function toggleNotificationDays() {
  const notifyCheckbox = document.querySelector("#notifications");
  const notifyDaysBefore = document.querySelector("#notify_days_before");
  notifyDaysBefore.disabled = !notifyCheckbox.checked;
}

function multiSelectElements(wrapperId) {
  const wrapper = document.querySelector(`#${wrapperId}`);
  return {
    wrapper,
    toggle: wrapper.querySelector(".multi-select-toggle"),
    list: wrapper.querySelector(".multi-select-options"),
    input: wrapper.querySelector("input[type='hidden']"),
  };
}

function getMultiSelection(wrapperId) {
  const { input } = multiSelectElements(wrapperId);
  return input.value === "" ? [] : input.value.split(",");
}

function setMultiSelection(wrapperId, ids) {
  const { wrapper, list, input } = multiSelectElements(wrapperId);
  const options = list.querySelectorAll("li[role='option']");
  const wanted = ids.map(String).filter(id => list.querySelector(`li[data-value="${id}"]`));
  if (wanted.length === 0 && options.length > 0) {
    wanted.push(options[0].dataset.value);
  }
  options.forEach(option => {
    option.setAttribute("aria-selected", wanted.includes(option.dataset.value) ? "true" : "false");
  });
  input.value = wanted.join(",");
  const names = wanted.map(id => list.querySelector(`li[data-value="${id}"] .multi-select-name`).textContent.trim());
  wrapper.querySelector(".multi-select-label").textContent = names.length > 0 ? names.join(", ") : wrapper.dataset.placeholder;
}

function toggleMultiOption(wrapperId, option) {
  const current = getMultiSelection(wrapperId);
  const id = option.dataset.value;
  if (current.includes(id)) {
    if (current.length === 1) {
      return;
    }
    setMultiSelection(wrapperId, current.filter(value => value !== id));
  } else if (wrapperId === "category_select" && id === "1") {
    setMultiSelection(wrapperId, ["1"]);
  } else if (wrapperId === "category_select") {
    setMultiSelection(wrapperId, [...current.filter(value => value !== "1"), id]);
  } else {
    setMultiSelection(wrapperId, [...current, id]);
  }
}

function closeMultiSelect(wrapperId) {
  const { wrapper, toggle, list } = multiSelectElements(wrapperId);
  wrapper.classList.remove("is-open");
  list.hidden = true;
  toggle.setAttribute("aria-expanded", "false");
}

function openMultiSelect(wrapperId) {
  const { wrapper, toggle, list } = multiSelectElements(wrapperId);
  wrapper.classList.add("is-open");
  list.hidden = false;
  toggle.setAttribute("aria-expanded", "true");
  const first = list.querySelector("li[aria-selected='true']") || list.querySelector("li");
  if (first) {
    first.focus();
  }
}

function initMultiSelect(wrapperId) {
  const { wrapper, toggle, list } = multiSelectElements(wrapperId);
  list.querySelectorAll("li").forEach(option => option.tabIndex = -1);

  toggle.addEventListener("click", () => {
    wrapper.classList.contains("is-open") ? closeMultiSelect(wrapperId) : openMultiSelect(wrapperId);
  });

  toggle.addEventListener("keydown", event => {
    if (event.key === "ArrowDown" || event.key === "ArrowUp") {
      event.preventDefault();
      openMultiSelect(wrapperId);
    }
  });

  list.addEventListener("click", event => {
    const option = event.target.closest("li[role='option']");
    if (option) {
      toggleMultiOption(wrapperId, option);
      option.focus();
    }
  });

  list.addEventListener("keydown", event => {
    const options = Array.from(list.querySelectorAll("li"));
    const index = options.indexOf(document.activeElement);
    if (event.key === "ArrowDown") {
      event.preventDefault();
      options[Math.min(index + 1, options.length - 1)].focus();
    } else if (event.key === "ArrowUp") {
      event.preventDefault();
      options[Math.max(index - 1, 0)].focus();
    } else if (event.key === " " || event.key === "Enter") {
      event.preventDefault();
      if (index >= 0) {
        toggleMultiOption(wrapperId, options[index]);
      }
    } else if (event.key === "Escape" || event.key === "Tab") {
      if (event.key === "Escape") {
        event.stopPropagation();
      }
      closeMultiSelect(wrapperId);
      toggle.focus();
    }
  });

  document.addEventListener("mousedown", event => {
    if (wrapper.classList.contains("is-open") && !wrapper.contains(event.target)) {
      closeMultiSelect(wrapperId);
    }
  });

  setMultiSelection(wrapperId, getMultiSelection(wrapperId));
}

const multiSelectIds = ["payer_user_select", "category_select"];

function initMultiSelects() {
  multiSelectIds.forEach(id => {
    if (document.querySelector(`#${id}`)) {
      initMultiSelect(id);
    }
  });
}

function resetForm() {
  const id = document.querySelector("#id");
  id.value = "";
  const formTitle = document.querySelector("#form-title");
  formTitle.textContent = translate('add_income');
  const logo = document.querySelector("#form-logo");
  logo.src = "";
  logo.style = 'display: none';
  const logoUrl = document.querySelector("#logo-url");
  logoUrl.value = "";
  const logoSearchButton = document.querySelector("#logo-search-button");
  logoSearchButton.classList.add("disabled");
  const submitButton = document.querySelector("#save-button");
  submitButton.disabled = false;
  const form = document.querySelector("#subs-form");
  form.reset();
  const autoRenew = document.querySelector("#auto_renew");
  autoRenew.checked = true;
  autoRenew.disabled = false;
  const startDate = document.querySelector("#start_date");
  startDate.value = new Date().toISOString().split('T')[0];
  const notifyDaysBefore = document.querySelector("#notify_days_before");
  notifyDaysBefore.disabled = true;
  const replacementSelect = document.querySelector("#replacement_income_id");
  if (replacementSelect) replacementSelect.value = "0";
  const replacementWrap = document.querySelector("#replacement_subscritpion");
  if (replacementWrap) replacementWrap.classList.add("hide");
  multiSelectIds.forEach(id => {
    setMultiSelection(id, []);
    closeMultiSelect(id);
  });
  toggleOneTimeIncomeCycleUI(false);
  closeLogoSearch();
  const deleteButton = document.querySelector("#deletesub");
  deleteButton.style = 'display: none';
  deleteButton.removeAttribute("onClick");
}

function logoFilenameForCurrentTheme(item) {
  if (!item.logo_text_color || !item.logo_variant) {
    return item.logo;
  }
  const nativeTheme = item.logo_text_color === 'dark' ? 'light' : 'dark';
  const currentTheme = document.body.classList.contains('dark') ? 'dark' : 'light';
  return currentTheme === nativeTheme ? item.logo : item.logo_variant;
}

function fillEditFormFields(income) {
  const formTitle = document.querySelector("#form-title");
  formTitle.textContent = translate('edit_income');
  const logo = document.querySelector("#form-logo");
  const logoFile = income.logo !== null && income.logo !== "" ? "images/uploads/logos/" + logoFilenameForCurrentTheme(income) : "";
  if (logoFile) {
    logo.src = logoFile;
    logo.style = 'display: block';
  }
  const logoSearchButton = document.querySelector("#logo-search-button");
  logoSearchButton.classList.remove("disabled");
  document.querySelector("#id").value = income.id;
  document.querySelector("#name").value = income.name;
  document.querySelector("#price").value = income.price;
  document.querySelector("#currency").value = income.currency_id.toString();
  document.querySelector("#frequency").value = income.frequency;
  document.querySelector("#cycle").value = income.cycle;
  toggleOneTimeIncomeCycleUI(Number(income.cycle) === 5);

  document.querySelector("#payment_method").value = income.payment_method_id;
  setMultiSelection("category_select", income.category_ids && income.category_ids.length > 0
    ? income.category_ids
    : [income.category_id]);
  setMultiSelection("payer_user_select", income.payer_user_ids && income.payer_user_ids.length > 0
    ? income.payer_user_ids
    : [income.payer_user_id]);
  const folderSelect = document.querySelector("#folder");
  if (folderSelect) {
    folderSelect.value = income.folder_id ?? 0;
  }

  document.querySelector("#start_date").value = income.start_date;
  document.querySelector("#next_payment").value = income.next_payment;
  document.querySelector("#cancellation_date").value = income.cancellation_date;
  document.querySelector("#notes").value = income.notes;
  document.querySelector("#inactive").checked = Boolean(income.inactive);
  document.querySelector("#url").value = income.url;

  const autoRenew = document.querySelector("#auto_renew");
  if (autoRenew) {
    autoRenew.checked = Boolean(Number(income.auto_renew));
  }

  const notifications = document.querySelector("#notifications");
  if (notifications) {
    notifications.checked = Boolean(Number(income.notify));
  }

  const notifyDaysBefore = document.querySelector("#notify_days_before");
  notifyDaysBefore.value = income.notify_days_before ?? -1;
  notifyDaysBefore.disabled = Number(income.notify) !== 1;

  const replacementSelect = document.querySelector("#replacement_income_id");
  if (replacementSelect) {
    replacementSelect.value = income.replacement_income_id ?? 0;
  }
  const replacementWrap = document.querySelector("#replacement_subscritpion");
  if (replacementWrap) {
    replacementWrap.classList.toggle("hide", !income.inactive);
  }

  const deleteButton = document.querySelector("#deletesub");
  deleteButton.style = 'display: block';
  deleteButton.setAttribute("onClick", `deleteIncome(event, ${income.id})`);

  document.getElementById('subscription-form').classList.add("is-open");
}

function openEditIncome(event, id) {
  event.stopPropagation();
  scrollTopBeforeOpening = window.scrollY;
  document.querySelector('body').classList.add('no-scroll');
  fetch(`endpoints/income/get.php?id=${id}`)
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
        fillEditFormFields(data);
      }
    })
    .catch((error) => {
      console.log(error);
      showErrorMessage(translate('failed_to_load_income'));
    });
}

function addIncome() {
  resetForm();
  const modal = document.getElementById('subscription-form');
  document.querySelector("#start_date").value = new Date().toISOString().split('T')[0];
  modal.classList.add("is-open");
  document.querySelector('body').classList.add('no-scroll');
}

function closeAddIncome() {
  const modal = document.getElementById('subscription-form');
  modal.classList.remove("is-open");
  document.querySelector('body').classList.remove('no-scroll');
  if (shouldScroll) {
    window.scrollTo(0, scrollTopBeforeOpening);
  }
  resetForm();
}

function handleFileSelect(event) {
  const fileInput = event.target;
  const logoPreview = document.querySelector('.logo-preview');
  const logoImg = logoPreview.querySelector('img');
  document.querySelector("#logo-url").value = "";

  if (fileInput.files && fileInput.files[0]) {
    const reader = new FileReader();
    reader.onload = function (e) {
      logoImg.src = e.target.result;
      logoImg.style.display = 'block';
    };
    reader.readAsDataURL(fileInput.files[0]);
  }
}

function deleteIncome(event, id) {
  event.stopPropagation();
  event.preventDefault();

  if (!confirm(translate('confirm_delete_income'))) {
    return;
  }

  fetch("endpoints/income/delete.php", {
    method: "POST",
    headers: {
      "Content-Type": "application/json",
      "X-CSRF-Token": window.csrfToken,
    },
    body: JSON.stringify({ id: id }),
  })
    .then((response) => response.json())
    .then((data) => {
      if (data.success) {
        showSuccessMessage(translate('income_deleted'));
        fetchIncomes(null, null, "delete");
        closeAddIncome();
        closeSubscriptionDetails();
      } else {
        showErrorMessage(data.message || translate('error_deleting_income'));
      }
    })
    .catch((error) => {
      console.error("Error:", error);
      showErrorMessage(translate('error_deleting_income'));
    });
}

function cloneIncome(event, id) {
  event.stopPropagation();
  event.preventDefault();

  fetch("endpoints/income/clone.php", {
    method: "POST",
    headers: {
      "Content-Type": "application/json",
      "X-CSRF-Token": window.csrfToken,
    },
    body: JSON.stringify({ id: id }),
  })
    .then((response) => {
      if (!response.ok) {
        throw new Error(translate("network_response_error"));
      }
      return response.json();
    })
    .then((data) => {
      if (data.success) {
        fetchIncomes(data.id, event, "clone");
        showSuccessMessage(decodeURI(data.message));
      } else {
        showErrorMessage(data.message || translate("error"));
      }
    })
    .catch((error) => {
      showErrorMessage(error.message || translate("error"));
    });
}

function renewIncome(event, id) {
  event.stopPropagation();
  event.preventDefault();

  fetch("endpoints/income/renew.php", {
    method: "POST",
    headers: {
      "Content-Type": "application/json",
      "X-CSRF-Token": window.csrfToken,
    },
    body: JSON.stringify({ id: id }),
  })
    .then((response) => {
      if (!response.ok) {
        throw new Error(translate("network_response_error"));
      }
      return response.json();
    })
    .then((data) => {
      if (data.success) {
        fetchIncomes(data.id, event, "renew");
        showSuccessMessage(decodeURI(data.message));
      } else {
        showErrorMessage(data.message || translate("error"));
      }
    })
    .catch((error) => {
      showErrorMessage(error.message || translate("error"));
    });
}

function setSearchButtonStatus() {
  const nameInput = document.querySelector("#name");
  const hasSearchTerm = nameInput.value.trim().length > 0;
  const logoSearchButton = document.querySelector("#logo-search-button");
  logoSearchButton.classList.toggle("disabled", !hasSearchTerm);
}

function searchLogo() {
  const nameInput = document.querySelector("#name");
  const searchTerm = nameInput.value.trim();
  if (searchTerm === "") {
    nameInput.focus();
    return;
  }

  const logoSearchPopup = document.querySelector("#logo-search-results");
  const logoSearchBackdrop = document.querySelector("#logo-search-backdrop");
  logoSearchPopup.classList.add("is-open");
  if (logoSearchBackdrop) {
    logoSearchBackdrop.classList.add("is-open");
  }
  const subscriptionForm = document.querySelector("#subscription-form");
  if (subscriptionForm) {
    subscriptionForm.classList.add("scroll-locked");
  }

  document.querySelector("#logo-search-query").value = searchTerm;
  runLogoSearch(searchTerm);
}

function submitLogoSearch() {
  const queryInput = document.querySelector("#logo-search-query");
  const searchTerm = queryInput.value.trim();
  if (searchTerm === "") {
    queryInput.focus();
    return;
  }
  runLogoSearch(searchTerm);
}

const logoSearchQueryInput = document.querySelector("#logo-search-query");
const logoSearchSubmitButton = document.querySelector("#logo-search-submit");

if (logoSearchQueryInput && logoSearchSubmitButton) {
  logoSearchSubmitButton.addEventListener("click", submitLogoSearch);
  logoSearchQueryInput.addEventListener("keydown", function (event) {
    if (event.key === "Enter") {
      event.preventDefault();
      submitLogoSearch();
    }
  });
}

function runLogoSearch(searchTerm) {
  const logoSearchPopup = document.querySelector("#logo-search-results");
  const logoResults = document.querySelector("#logo-search-images");
  const logoNav = document.querySelector("#logo-search-nav");
  const logoSearchTitle = document.querySelector("#logo-search-title");
  if (logoSearchTitle) {
    logoSearchTitle.textContent = `${logoSearchTitle.dataset.title}: ${searchTerm}`;
  }

  const encodedSearchTerm = encodeURIComponent(searchTerm);
  const sources = [
    { label: 'selfh.st', url: `endpoints/logos/icon_search.php?search=${encodedSearchTerm}&source=selfhst` },
    { label: 'Dashboard Icons', url: `endpoints/logos/icon_search.php?search=${encodedSearchTerm}&source=dashboardicons` },
    { label: 'DuckDuckGo', url: `endpoints/logos/search.php?search=${encodedSearchTerm}&source=duckduckgo` },
    { label: 'Brave', url: `endpoints/logos/search.php?search=${encodedSearchTerm}&source=brave` },
  ];

  if (logoSearchPopup.dataset.googleSearch) {
    sources.unshift({ label: 'Google', url: `endpoints/logos/google_search.php?search=${encodedSearchTerm}` });
  }

  logoResults.innerHTML = "";
  if (logoNav) logoNav.innerHTML = "";

  sources.forEach(source => {
    const section = document.createElement("div");
    section.className = "logo-search-section";

    const title = document.createElement("h4");
    title.textContent = source.label;
    section.appendChild(title);

    const resultsContainer = document.createElement("div");
    resultsContainer.className = "logo-search-section-results";
    section.appendChild(resultsContainer);

    logoResults.appendChild(section);
    showSearchState(resultsContainer, 'loading');

    if (logoNav) {
      const navItem = document.createElement("button");
      navItem.type = "button";
      navItem.className = "logo-search-nav-item";
      navItem.textContent = source.label;
      navItem.onclick = function () {
        const targetTop = section.getBoundingClientRect().top - logoResults.getBoundingClientRect().top + logoResults.scrollTop;
        logoResults.scrollTo({ top: targetTop, behavior: 'smooth' });
      };
      logoNav.appendChild(navItem);
    }

    fetchLogoSearchSource(source.url)
      .then(data => {
        if (data.results && data.results.length > 0) {
          displayImageResults(data.results, resultsContainer);
        } else if (data.error) {
          showSearchState(resultsContainer, 'error');
        } else {
          showSearchState(resultsContainer, 'empty');
        }
      })
      .catch(() => {
        showSearchState(resultsContainer, 'error');
      });
  });
}

function fetchLogoSearchSource(url, retry = true) {
  return fetch(url, {
    cache: "no-store",
    headers: { "Accept": "application/json" },
  })
    .then(response => {
      if (!response.ok) throw new Error(`HTTP ${response.status}`);
      return response.text();
    })
    .then(body => JSON.parse(body))
    .catch(error => {
      if (retry) {
        return new Promise(resolve => setTimeout(resolve, 600))
          .then(() => fetchLogoSearchSource(url, false));
      }
      throw error;
    });
}

function displayImageResults(imageSources, container) {
  container.innerHTML = "";
  imageSources.forEach(src => {
    const img = document.createElement("img");
    img.src = src.thumbnail || src.image;
    img.onclick = function () {
      const selectedUrl = getSupportedLogoUrl(src);
      if (selectedUrl) {
        selectWebLogo(selectedUrl, img.src);
      }
    };
    img.onerror = function () {
      this.parentNode.removeChild(this);
    };
    container.appendChild(img);
  });
}

function getSupportedLogoUrl(source) {
  if (source.image) {
    try {
      const imagePath = new URL(source.image, window.location.href).pathname.toLowerCase();
      if (/\.(png|jpe?g|gif|webp)$/.test(imagePath)) {
        return source.image;
      }
    } catch (error) { /* fall through */ }
  }
  return source.thumbnail || "";
}

function selectWebLogo(url, previewUrl = url) {
  closeLogoSearch();
  const logoPreview = document.querySelector("#form-logo");
  const logoUrl = document.querySelector("#logo-url");
  logoPreview.src = previewUrl;
  logoPreview.style.display = 'block';
  logoUrl.value = url;
}

function closeLogoSearch() {
  const logoSearchPopup = document.querySelector("#logo-search-results");
  logoSearchPopup.classList.remove("is-open");
  const logoSearchBackdrop = document.querySelector("#logo-search-backdrop");
  if (logoSearchBackdrop) {
    logoSearchBackdrop.classList.remove("is-open");
  }
  const subscriptionForm = document.querySelector("#subscription-form");
  if (subscriptionForm) {
    subscriptionForm.classList.remove("scroll-locked");
  }
  const logoSearchTitle = document.querySelector("#logo-search-title");
  if (logoSearchTitle) {
    logoSearchTitle.textContent = logoSearchTitle.dataset.title;
  }
  document.querySelector("#logo-search-images").innerHTML = "";
}

function renderIncomeLogo(income) {
  if (!income.logo) {
    return "";
  }
  if (!income.logo_text_color || !income.logo_variant) {
    return `<img src="${escapeHtml(income.logo)}" class="">`;
  }
  const nativeTheme = income.logo_text_color === "dark" ? "light" : "dark";
  return `<img src="${escapeHtml(income.logo)}" class="logo-theme-original" data-native-theme="${nativeTheme}">`
    + `<img src="${escapeHtml(income.logo_variant)}" class="logo-theme-variant" data-native-theme="${nativeTheme}">`;
}

function renderIncome(income, data) {
  const id = income.id;
  const labels = data.labels;
  const icons = data.icons;
  const hasLogo = !!income.logo;
  const extraClasses = " income-card"
    + (income.inactive ? " inactive" : "")
    + (income.auto_renew ? "" : " manual")
    + (income.folder_color ? " in-folder" : "")
    + (income.received_this_cycle ? " paid" : "");
  const folderAttrs = income.folder_color
    ? ` style="--folder-color: ${escapeHtml(income.folder_color)}" title="${escapeHtml(income.folder_name)}"`
    : "";

  const canMarkReceived = income.can_toggle_received && !income.received_this_cycle;

  let mobileActions = "";
  if (data.mobile_navigation) {
    mobileActions = `
      <div class="mobile-actions" data-id="${id}">
        <button class="mobile-action-clone"></button>
        <button class="mobile-action-clone" onClick="cloneIncome(event, ${id})">${icons.clone} ${escapeHtml(labels.clone)}</button>
        <button class="mobile-action-delete" onClick="deleteIncome(event, ${id})">${icons.delete} ${escapeHtml(labels.delete)}</button>
        ${income.can_renew ? `<button class="mobile-action-renew" onClick="renewIncome(event, ${id})">${icons.renew} ${escapeHtml(labels.renew)}</button>` : ""}
        ${canMarkReceived ? `<button class="mobile-action-paid" onClick="markIncomeReceived(event, ${id})">${icons.paid} ${escapeHtml(labels.received)}</button>` : ""}
        <button class="mobile-action-edit" onClick="openEditIncome(event, ${id})">${icons.edit} ${escapeHtml(labels.edit)}</button>
      </div>`;
  }

  const cycleIcon = income.auto_renew ? icons.automatic : icons.manual;
  const originalPrice = income.original_price
    ? `<span class="original_price">(${escapeHtml(income.original_price)})</span>`
    : "";
  const paymentIcon = income.payment_method_icon
    ? `<img src="${escapeHtml(income.payment_method_icon)}" title="${escapeHtml(labels.payout_method)}: ${escapeHtml(income.payment_method_name)}" />`
    : "";
  const expandClass = data.mobile_navigation ? "mobileNavigationHideOnMobile" : "";
  const renewItem = income.can_renew
    ? `<li class="renew" title="${escapeHtml(labels.renew)}" onClick="renewIncome(event, ${id})"><i class="fa-solid fa-rotate-right"></i> ${escapeHtml(labels.renew)}</li>`
    : "";
  const renewBackAction = income.can_renew
    ? `<button type="button" class="back-action" onClick="unflipCard(${id}); renewIncome(event, ${id})"><i class="fa-solid fa-rotate-right"></i> ${escapeHtml(labels.renew)}</button>`
    : "";

  let receivedItem = "";
  if (income.can_toggle_received) {
    receivedItem = income.received_this_cycle
      ? `<li class="mark-paid" title="${escapeHtml(labels.mark_as_unreceived)}" onClick="unmarkIncomeReceived(event, ${id})"><i class="fa-regular fa-circle-xmark"></i> ${escapeHtml(labels.mark_as_unreceived)}</li>`
      : `<li class="mark-paid" title="${escapeHtml(labels.mark_as_received)}" onClick="markIncomeReceived(event, ${id})"><i class="fa-solid fa-circle-check"></i> ${escapeHtml(labels.mark_as_received)}</li>`;
  }
  const progress = income.progress !== null
    ? `<div class="subscription-progress-container"><span class="subscription-progress income-progress" style="width: ${Number(income.progress)}%;"></span></div>`
    : "";
  let statusPill = "";
  if (!income.inactive && (income.one_time || !income.auto_renew)) {
    if (income.received_this_cycle) {
      statusPill = `<span class="income-status-pill received">${escapeHtml(labels.received || "")}</span>`;
    } else if (income.one_time && !income.auto_renew) {
      statusPill = `<span class="income-status-pill pending">${escapeHtml(labels.pending_confirmation || "")}</span>`;
    }
  }

  return `
    <div class="subscription-container">
      ${mobileActions}
      <label class="bulk-select">
        <input type="checkbox" class="bulk-select-checkbox" value="${id}" onChange="updateBulkSelection()">
      </label>
      <div class="subscription${extraClasses}"${folderAttrs} onClick="showIncomeDetails(event, ${id})" data-id="${id}" data-name="${escapeHtml(income.name)}">
        <div class="subscription-main">
          <span class="logo ${hasLogo ? "" : "hideOnMobile"}">${hasLogo ? renderIncomeLogo(income) : icons.logo}</span>
          <span class="name ${hasLogo ? "hideOnMobile" : ""}"><span class="income-name-text">${escapeHtml(income.name)}</span>${statusPill}</span>
          <span class="cycle" title="${escapeHtml(income.cycle_title)}">${cycleIcon} ${escapeHtml(income.billing_cycle)}</span>
          <span class="next">${escapeHtml(income.next_payment)}</span>
          <span class="price"><span class="value income-amount">${escapeHtml(income.price)} ${originalPrice}</span></span>
          <span class="payment_method">${paymentIcon}</span>
          <button type="button" class="actions-expand ${expandClass}" onClick="expandActions(event, ${id})">
            <i class="fas fa-ellipsis-v"></i>
          </button>
          <ul class="actions">
            <li class="edit" title="${escapeHtml(labels.edit_income)}" onClick="openEditIncome(event, ${id})"><i class="fa-solid fa-pen-to-square"></i> ${escapeHtml(labels.edit_income)}</li>
            <li class="delete" title="${escapeHtml(labels.delete)}" onClick="deleteIncome(event, ${id})"><i class="fa-solid fa-trash-can"></i> ${escapeHtml(labels.delete)}</li>
            <li class="clone" title="${escapeHtml(labels.clone)}" onClick="cloneIncome(event, ${id})"><i class="fa-solid fa-copy"></i> ${escapeHtml(labels.clone)}</li>
            ${renewItem}
            ${receivedItem}
          </ul>
        </div>
        <div class="subscription-back" inert>
          <div class="subscription-back-header">
            <span class="subscription-back-title">${escapeHtml(income.name)}</span>
            <button type="button" class="subscription-back-close" onClick="event.stopPropagation(); unflipCard(${id})" title="${escapeHtml(labels.cancel)}">
              <i class="fa-solid fa-xmark"></i>
            </button>
          </div>
          <button type="button" class="back-action" onClick="unflipCard(${id}); openEditIncome(event, ${id})"><i class="fa-solid fa-pen-to-square"></i> ${escapeHtml(labels.edit)}</button>
          <button type="button" class="back-action" onClick="unflipCard(${id}); cloneIncome(event, ${id})"><i class="fa-solid fa-copy"></i> ${escapeHtml(labels.clone)}</button>
          ${renewBackAction}
          <button type="button" class="back-action delete" onClick="unflipCard(${id}); deleteIncome(event, ${id})"><i class="fa-solid fa-trash-can"></i> ${escapeHtml(labels.delete)}</button>
        </div>
      </div>
      ${progress}
    </div>`;
}

function renderIncomes(data) {
  if (data.incomes.length === 0 && data.total === 0) {
    const messages = data.messages;
    return `
      <div class="no-matching-subscriptions">
        <p>${escapeHtml(messages.no_matching_incomes)}</p>
        <button class="button" onClick="clearFilters()">
          <span class="fa-solid fa-minus-circle"></span> ${escapeHtml(messages.clear_filters)}
        </button>
        <img src="images/siteimages/empty.png" alt="${escapeHtml(messages.empty_page)}" />
      </div>`;
  }

  return data.incomes.map(income => {
    const headings = income.headings
      .map(heading => `<div class="subscription-list-title">${escapeHtml(heading)}</div>`)
      .join("");
    return headings + renderIncome(income, data);
  }).join("");
}

function updateFolderCards(folders) {
  if (!folders) return;
  Object.keys(folders).forEach(folderId => {
    const card = document.querySelector(`.folder-card[data-folderid="${folderId}"]`);
    if (!card) return;
    const meta = card.querySelector('.folder-card-meta');
    if (meta) meta.textContent = folders[folderId].meta;
    const total = card.querySelector('.folder-card-total');
    if (total && total.firstChild && total.firstChild.nodeType === Node.TEXT_NODE) {
      total.firstChild.nodeValue = ` ${folders[folderId].total} `;
    }
  });
}

function fetchIncomes(id, event, initiator) {
  const container = document.querySelector("#subscriptions");
  let url = "endpoints/incomes/get.php";

  if (activeFilters['categories'].length > 0) {
    url += `?categories=${activeFilters['categories']}`;
  }
  if (activeFilters['folders'].length > 0) {
    url += url.includes("?") ? `&folders=${activeFilters['folders']}` : `?folders=${activeFilters['folders']}`;
  }
  if (activeFilters['members'].length > 0) {
    url += url.includes("?") ? `&members=${activeFilters['members']}` : `?members=${activeFilters['members']}`;
  }
  if (activeFilters['payments'].length > 0) {
    url += url.includes("?") ? `&payments=${activeFilters['payments']}` : `?payments=${activeFilters['payments']}`;
  }
  if (activeFilters['state'] !== "") {
    url += url.includes("?") ? `&state=${activeFilters['state']}` : `?state=${activeFilters['state']}`;
  }
  if (activeFilters['renewalType'] !== "") {
    url += url.includes("?") ? `&renewalType=${activeFilters['renewalType']}` : `?renewalType=${activeFilters['renewalType']}`;
  }
  if (activeFilters['notifications'].length > 0) {
    url += url.includes("?") ? `&notifications=${activeFilters['notifications']}` : `?notifications=${activeFilters['notifications']}`;
  }
  if (activeFilters['paidStatus'] !== "") {
    url += url.includes("?") ? `&paidStatus=${activeFilters['paidStatus']}` : `?paidStatus=${activeFilters['paidStatus']}`;
  }

  fetch(url)
    .then(response => response.json().catch(() => null).then(data => ({ response, data })))
    .then(({ response, data }) => {
      if (!data) {
        throw new Error(`Unexpected response (${response.status})`);
      }
      if (data.success) {
        container.innerHTML = renderIncomes(data);
        updateFolderCards(data.folders);
        const mainActions = document.querySelector("#main-actions");
        if (data.total > 0 || data.incomes.length > 0) {
          mainActions.classList.remove("hidden");
        }
      } else {
        container.innerHTML = `<p class="no-matching-subscriptions">${escapeHtml(data.message || "")}</p>`;
      }

      if (initiator === "clone" && id && event) {
        openEditIncome(event, id);
      }

      setSwipeElements();
      updateBulkSelection();
      searchIncomes();
    })
    .catch(error => {
      console.error(translate('error_reloading_subscription'), error);
    });
}

function setIncomesView(view) {
  const container = document.querySelector("#subscriptions");
  container.classList.toggle("grid-view", view === "grid");
  document.querySelectorAll('.subscription').forEach((card) => {
    setCardFlipped(card, false);
    card.style.transform = '';
    card.style.transition = '';
    card.style.zIndex = '';
  });
  document.querySelector("#view-list-button").classList.toggle("selected", view !== "grid");
  document.querySelector("#view-grid-button").classList.toggle("selected", view === "grid");

  const expirationDate = new Date();
  expirationDate.setFullYear(expirationDate.getFullYear() + 1);
  document.cookie = "incomesView=" + view + "; expires=" + expirationDate.toUTCString() + "; SameSite=Lax";
}

function setSortOption(sortOption) {
  const sortOptionsContainer = document.querySelector("#sort-options");
  sortOptionsContainer.querySelectorAll("li").forEach((option) => {
    option.classList.toggle("selected", option.getAttribute("id") === "sort-" + sortOption);
  });
  const expirationDate = new Date();
  expirationDate.setDate(expirationDate.getDate() + 30);
  document.cookie = 'incomeSortOrder=' + encodeURIComponent(sortOption) + '; expires=' + expirationDate.toUTCString() + '; SameSite=Lax';
  fetchIncomes(null, null, "sort");
  toggleSortOptions();
}

function convertSvgToPng(file, callback) {
  const reader = new FileReader();
  reader.onload = function (e) {
    const img = new Image();
    img.src = e.target.result;
    img.onload = function () {
      const canvas = document.createElement('canvas');
      canvas.width = img.width;
      canvas.height = img.height;
      canvas.getContext('2d').drawImage(img, 0, 0);
      const pngDataUrl = canvas.toDataURL('image/png');
      callback(dataURLtoFile(pngDataUrl, file.name.replace(".svg", ".png")));
    };
  };
  reader.readAsDataURL(file);
}

function dataURLtoFile(dataurl, filename) {
  const arr = dataurl.split(',');
  const mime = arr[0].match(/:(.*?);/)[1];
  const bstr = atob(arr[1]);
  let n = bstr.length;
  const u8arr = new Uint8Array(n);
  while (n--) {
    u8arr[n] = bstr.charCodeAt(n);
  }
  return new File([u8arr], filename, { type: mime });
}

function submitFormData(formData, submitButton, endpoint) {
  fetch(endpoint, {
    method: "POST",
    headers: {
      "X-CSRF-Token": window.csrfToken,
    },
    body: formData,
  })
    .then((response) => response.json())
    .then((data) => {
      if (data.status === "Success") {
        showSuccessMessage(data.message);
        if (data.logo_warning) {
          showErrorMessage(data.logo_warning);
        }
        fetchIncomes(null, null, "add");
        closeAddIncome();
      } else {
        showErrorMessage(data.message || translate("unknown_error"));
      }
    })
    .catch((error) => {
      console.error(error);
      showErrorMessage(translate("unknown_error"));
    })
    .finally(() => {
      submitButton.disabled = false;
    });
}

function toggleOneTimeIncomeCycleUI(isOneTime) {
  const frequencySelect = document.querySelector("#frequency");
  const autofillDesktop = document.querySelector("#autofill-next-payment-button.hideOnMobile");
  const labelRecurring = document.querySelector("#next-payment-label-recurring");
  const labelOnetime = document.querySelector("#next-payment-label-onetime");
  const autoRenewTitle = document.querySelector("#auto-renew-title");
  const autoRenewLabel = document.querySelector("#auto-renew-label");
  const cancellationField = document.querySelector("#cancellation-date-field");

  if (isOneTime) {
    if (frequencySelect) frequencySelect.style.display = 'none';
    if (autofillDesktop) autofillDesktop.style.display = 'none';
    if (labelRecurring) labelRecurring.style.display = 'none';
    if (labelOnetime) labelOnetime.style.display = '';
    if (autoRenewTitle) autoRenewTitle.textContent = autoRenewTitle.dataset.onetime;
    if (autoRenewLabel) autoRenewLabel.textContent = autoRenewLabel.dataset.onetime;
    if (cancellationField) cancellationField.style.display = 'none';
  } else {
    if (frequencySelect) frequencySelect.style.display = '';
    if (autofillDesktop) autofillDesktop.style.display = '';
    if (labelRecurring) labelRecurring.style.display = '';
    if (labelOnetime) labelOnetime.style.display = 'none';
    if (autoRenewTitle) autoRenewTitle.textContent = autoRenewTitle.dataset.recurring;
    if (autoRenewLabel) autoRenewLabel.textContent = autoRenewLabel.dataset.recurring;
    if (cancellationField) cancellationField.style.display = '';
  }
}

document.addEventListener('DOMContentLoaded', function () {
  const cycleSelectEl = document.querySelector("#cycle");
  if (cycleSelectEl) {
    cycleSelectEl.addEventListener("change", function () {
      toggleOneTimeIncomeCycleUI(this.value === "5");
    });
  }
});

document.addEventListener('DOMContentLoaded', function () {
  initMultiSelects();

  const incomeForm = document.querySelector("#subs-form");
  const submitButton = document.querySelector("#save-button");
  const endpoint = "endpoints/income/add.php";

  incomeForm.addEventListener("submit", function (e) {
    e.preventDefault();
    submitButton.disabled = true;

    const cycleVal = document.querySelector("#cycle")?.value;
    if (cycleVal === "5") {
      const freq = document.querySelector("#frequency");
      if (freq) freq.value = 1;
      const cancellationDate = document.querySelector("#cancellation_date");
      if (cancellationDate) cancellationDate.value = "";
    }

    const formData = new FormData(incomeForm);
    const fileInput = document.querySelector("#logo");
    const file = fileInput.files[0];

    if (file && file.type === "image/svg+xml") {
      convertSvgToPng(file, function (pngFile) {
        formData.set("logo", pngFile);
        submitFormData(formData, submitButton, endpoint);
      });
    } else {
      submitFormData(formData, submitButton, endpoint);
    }
  });

  document.addEventListener('mousedown', function (event) {
    const sortOptions = document.querySelector('#sort-options');
    const sortButton = document.querySelector("#sort-button");
    if (sortOptions && sortButton && !sortOptions.contains(event.target) && !sortButton.contains(event.target) && isSortOptionsOpen) {
      sortOptions.classList.remove('is-open');
      isSortOptionsOpen = false;
    }
  });
});

function searchIncomes() {
  const searchInput = document.querySelector("#search");
  const searchContainer = searchInput.parentElement;
  const searchTerm = searchInput.value.trim().toLowerCase();

  searchContainer.classList.toggle("has-text", searchTerm.length > 0);

  document.querySelectorAll(".subscription").forEach(card => {
    const name = card.getAttribute('data-name').toLowerCase();
    card.parentElement.classList.toggle("hide", !name.includes(searchTerm));
  });
}

function clearSearch() {
  const searchInput = document.querySelector("#search");
  searchInput.value = "";
  searchInput.parentElement.classList.remove("mobile-expanded");
  searchIncomes();
}

function toggleMobileSearch() {
  document.querySelector(".top-actions .search").classList.add("mobile-expanded");
  document.querySelector("#search").focus();
}

function closeSubMenus() {
  document.querySelectorAll('.filtermenu-submenu-content').forEach(subMenu => {
    subMenu.classList.remove('is-open');
  });
}

function setSwipeElements() {
  if (window.mobileNavigation) {
    document.querySelectorAll('.subscription').forEach((element) => {
      let startX = 0, startY = 0, translateX = 0;
      const actionButtons = element.closest('.subscription-container')?.querySelectorAll('.mobile-actions > button').length ?? 4;
      const maxTranslateX = -60 * Math.max(1, actionButtons - 1);

      element.addEventListener('touchstart', (e) => {
        if (element.closest('.subscriptions.grid-view')) return;
        startX = e.touches[0].clientX;
        startY = e.touches[0].clientY;
        element.style.transition = '';
      });

      element.addEventListener('touchmove', (e) => {
        if (element.closest('.subscriptions.grid-view')) return;
        const diffX = e.touches[0].clientX - startX;
        const diffY = e.touches[0].clientY - startY;
        if (Math.abs(diffX) > Math.abs(diffY)) {
          e.preventDefault();
          if (!(translateX === maxTranslateX && diffX < 0)) {
            translateX = Math.min(0, Math.max(maxTranslateX, diffX));
            element.style.transform = `translateX(${translateX}px)`;
          }
        }
      });

      element.addEventListener('touchend', () => {
        if (element.closest('.subscriptions.grid-view')) return;
        translateX = translateX < maxTranslateX / 2 ? maxTranslateX : 0;
        element.style.transition = 'transform 0.2s ease';
        element.style.transform = `translateX(${translateX}px)`;
        element.style.zIndex = '1';
      });
    });
  }
}

const activeFilters = [];
activeFilters['categories'] = [];
activeFilters['folders'] = [];
activeFilters['members'] = [];
activeFilters['payments'] = [];
activeFilters['state'] = "";
activeFilters['renewalType'] = "";
activeFilters['notifications'] = [];
activeFilters['paidStatus'] = "";

document.addEventListener("DOMContentLoaded", function () {
  const filtermenu = document.querySelector('#filtermenu-button');
  filtermenu.addEventListener('click', function () {
    this.parentElement.querySelector('.filtermenu-content').classList.toggle('is-open');
    closeSubMenus();
  });

  document.addEventListener('click', function (e) {
    const filtermenuContent = document.querySelector('.filtermenu-content');
    if (filtermenuContent && filtermenuContent.classList.contains('is-open')) {
      const subMenus = document.querySelectorAll('.filtermenu-submenu');
      const clickedInsideSubmenu = Array.from(subMenus).some(subMenu => subMenu.contains(e.target) || subMenu === e.target);
      if (!filtermenu.contains(e.target) && !clickedInsideSubmenu) {
        closeSubMenus();
        filtermenuContent.classList.remove('is-open');
      }
    }
  });

  setSwipeElements();
});

function toggleSubMenu(subMenu) {
  const el = document.getElementById("filter-" + subMenu);
  if (el.classList.contains("is-open")) {
    closeSubMenus();
  } else {
    closeSubMenus();
    el.classList.add("is-open");
  }
}

function toggleReplacementIncome() {
  const checkbox = document.getElementById('inactive');
  const wrap = document.querySelector('#replacement_subscritpion');
  if (wrap) {
    wrap.classList.toggle('hide', !checkbox.checked);
  }
}

document.querySelectorAll('.filter-item').forEach(function (item) {
  item.addEventListener('click', function () {
    document.querySelector("#search").value = "";

    if (this.hasAttribute('data-categoryid')) {
      const id = this.getAttribute('data-categoryid');
      const idx = activeFilters['categories'].indexOf(id);
      if (idx >= 0) { activeFilters['categories'].splice(idx, 1); this.classList.remove('selected'); }
      else { activeFilters['categories'].push(id); this.classList.add('selected'); }
    } else if (this.hasAttribute('data-folderid')) {
      const id = this.getAttribute('data-folderid');
      const idx = activeFilters['folders'].indexOf(id);
      if (idx >= 0) { activeFilters['folders'].splice(idx, 1); this.classList.remove('selected'); }
      else { activeFilters['folders'].push(id); this.classList.add('selected'); }
      const folderCard = document.querySelector(`.folder-card[data-folderid="${id}"]`);
      if (folderCard) folderCard.classList.toggle('selected', this.classList.contains('selected'));
    } else if (this.hasAttribute('data-memberid')) {
      const id = this.getAttribute('data-memberid');
      const idx = activeFilters['members'].indexOf(id);
      if (idx >= 0) { activeFilters['members'].splice(idx, 1); this.classList.remove('selected'); }
      else { activeFilters['members'].push(id); this.classList.add('selected'); }
    } else if (this.hasAttribute('data-paymentid')) {
      const id = this.getAttribute('data-paymentid');
      const idx = activeFilters['payments'].indexOf(id);
      if (idx >= 0) { activeFilters['payments'].splice(idx, 1); this.classList.remove('selected'); }
      else { activeFilters['payments'].push(id); this.classList.add('selected'); }
    } else if (this.hasAttribute('data-state')) {
      const state = this.getAttribute('data-state');
      if (activeFilters['state'] === state) { activeFilters['state'] = ""; this.classList.remove('selected'); }
      else {
        activeFilters['state'] = state;
        Array.from(this.parentNode.children).forEach(s => s.classList.remove('selected'));
        this.classList.add('selected');
      }
    } else if (this.hasAttribute('data-renewaltype')) {
      const rt = this.getAttribute('data-renewaltype');
      if (activeFilters['renewalType'] === rt) { activeFilters['renewalType'] = ""; this.classList.remove('selected'); }
      else {
        activeFilters['renewalType'] = rt;
        Array.from(this.parentNode.children).forEach(s => s.classList.remove('selected'));
        this.classList.add('selected');
      }
    } else if (this.hasAttribute('data-paidstatus')) {
      const ps = this.getAttribute('data-paidstatus');
      if (activeFilters['paidStatus'] === ps) { activeFilters['paidStatus'] = ""; this.classList.remove('selected'); }
      else {
        activeFilters['paidStatus'] = ps;
        Array.from(this.parentNode.children).forEach(s => s.classList.remove('selected'));
        this.classList.add('selected');
      }
    } else if (this.hasAttribute('data-notificationtype')) {
      const nt = this.getAttribute('data-notificationtype');
      const idx = activeFilters['notifications'].indexOf(nt);
      if (idx >= 0) { activeFilters['notifications'].splice(idx, 1); this.classList.remove('selected'); }
      else { activeFilters['notifications'].push(nt); this.classList.add('selected'); }
    }

    const hasActive = activeFilters['categories'].length > 0 || activeFilters['folders'].length > 0 ||
      activeFilters['members'].length > 0 || activeFilters['payments'].length > 0 ||
      activeFilters['state'] !== "" || activeFilters['renewalType'] !== "" ||
      activeFilters['notifications'].length > 0 || activeFilters['paidStatus'] !== "";
    document.querySelector('#clear-filters').classList.toggle('hide', !hasActive);

    fetchIncomes(null, null, "filter");
  });
});

document.querySelectorAll('.folder-card').forEach(function (chip) {
  chip.addEventListener('click', function () {
    const folderId = this.getAttribute('data-folderid');
    const menuItem = document.querySelector(`.filter-item[data-folderid="${folderId}"]`);
    if (menuItem) menuItem.click();
  });
});

function clearFilters() {
  document.querySelector("#search").value = "";
  activeFilters['categories'] = [];
  activeFilters['folders'] = [];
  activeFilters['members'] = [];
  activeFilters['payments'] = [];
  activeFilters['state'] = "";
  activeFilters['renewalType'] = "";
  activeFilters['notifications'] = [];
  activeFilters['paidStatus'] = "";

  document.querySelectorAll('.filter-item').forEach(item => item.classList.remove('selected'));
  document.querySelectorAll('.folder-card').forEach(chip => chip.classList.remove('selected'));
  document.querySelector('#clear-filters').classList.add('hide');
  fetchIncomes(null, null, "clearfilters");
}

let currentActions = null;

document.addEventListener('click', function (event) {
  if (currentActions && !currentActions.contains(event.target)) {
    currentActions.classList.remove('is-open');
    currentActions = null;
  }
});

function setCardFlipped(card, flipped) {
  card.classList.toggle('flipped', flipped);
  const back = card.querySelector('.subscription-back');
  const front = card.querySelector('.subscription-main');
  if (back) back.inert = !flipped;
  if (front) front.inert = flipped;
}

function unflipCard(id) {
  const card = document.querySelector(`.subscription[data-id="${id}"]`);
  if (card) setCardFlipped(card, false);
}

function expandActions(event, id) {
  event.stopPropagation();
  event.preventDefault();
  const card = document.querySelector(`.subscription[data-id="${id}"]`);

  if (card.closest('.subscriptions.grid-view')) {
    document.querySelectorAll('.subscription.flipped').forEach((other) => {
      if (other !== card) setCardFlipped(other, false);
    });
    setCardFlipped(card, !card.classList.contains('flipped'));
    return;
  }

  const actions = card.querySelector('.actions');
  document.querySelectorAll('.actions.is-open').forEach((openAction) => {
    if (openAction !== actions) {
      openAction.classList.remove('is-open', 'open-above');
    }
  });

  actions.classList.toggle('is-open');
  if (actions.classList.contains('is-open')) {
    actions.classList.remove('open-above');
    if (actions.getBoundingClientRect().bottom > window.innerHeight) {
      actions.classList.add('open-above');
    }
    currentActions = actions;
  } else {
    actions.classList.remove('open-above');
    currentActions = null;
  }
}

function autoFillNextPaymentDate(e) {
  e.preventDefault();
  const frequencySelect = document.querySelector("#frequency");
  const cycleSelect = document.querySelector("#cycle");
  const startDate = document.querySelector("#start_date");
  const nextPayment = document.querySelector("#next_payment");

  if (!frequencySelect.value || !cycleSelect.value || !startDate.value || isNaN(Date.parse(startDate.value))) {
    return;
  }

  const today = new Date();
  const cycle = cycleSelect.value;
  const frequency = Number(frequencySelect.value);
  const nextDate = new Date(startDate.value);
  let safetyCounter = 0;

  while (nextDate <= today && safetyCounter < 1000) {
    switch (cycle) {
      case '1': nextDate.setDate(nextDate.getDate() + frequency); break;
      case '2': nextDate.setDate(nextDate.getDate() + 7 * frequency); break;
      case '3': nextDate.setMonth(nextDate.getMonth() + frequency); break;
      case '4': nextDate.setFullYear(nextDate.getFullYear() + frequency); break;
      default: safetyCounter = 1000; break;
    }
    safetyCounter++;
  }

  if (safetyCounter < 1000) {
    const pad = n => String(Math.floor(Math.abs(n))).padStart(2, '0');
    nextPayment.value = `${nextDate.getFullYear()}-${pad(nextDate.getMonth() + 1)}-${pad(nextDate.getDate())}`;
  }
}

function insertMarkdownSyntax(textarea, prefix, suffix, placeholder) {
  const start = textarea.selectionStart;
  const end = textarea.selectionEnd;
  const selected = textarea.value.slice(start, end) || placeholder;
  textarea.setRangeText(prefix + selected + suffix, start, end, 'select');
  textarea.focus();
  textarea.setSelectionRange(start + prefix.length, start + prefix.length + selected.length);
}

function applyNotesMarkdown(action) {
  const textarea = document.querySelector('#notes');
  if (!textarea) return;
  switch (action) {
    case 'bold': insertMarkdownSyntax(textarea, '**', '**', translate('notes_bold')); break;
    case 'italic': insertMarkdownSyntax(textarea, '_', '_', translate('notes_italic')); break;
    case 'list': {
      const start = textarea.selectionStart;
      const lineStart = textarea.value.lastIndexOf('\n', start - 1) + 1;
      textarea.setRangeText('- ', lineStart, lineStart, 'end');
      textarea.focus();
      break;
    }
    case 'link': insertMarkdownSyntax(textarea, '[', '](https://)', translate('notes_link')); break;
  }
}

function visibleBulkCheckboxes() {
  return Array.from(document.querySelectorAll(".subscription-container:not(.hide) .bulk-select-checkbox"));
}

function toggleBulkMode() {
  const active = document.querySelector("#subscriptions").classList.toggle("bulk-mode");
  document.querySelector("#bulk-toolbar").classList.toggle("is-open", active);
  document.querySelectorAll(".bulk-mode-button").forEach((button) => button.classList.toggle("selected", active));

  if (!active) {
    document.querySelectorAll(".bulk-select-checkbox").forEach((checkbox) => checkbox.checked = false);
    document.querySelector("#bulk-action").value = "";
    updateBulkActionValue();
  }
  updateBulkSelection();
}

function toggleBulkSelectAll(checked) {
  visibleBulkCheckboxes().forEach((checkbox) => checkbox.checked = checked);
  updateBulkSelection();
}

function updateBulkSelection() {
  const counter = document.querySelector("#bulk-selected-count");
  if (!counter) return;
  const checkboxes = visibleBulkCheckboxes();
  const selected = checkboxes.filter((checkbox) => checkbox.checked).length;
  const selectAll = document.querySelector("#bulk-select-all");

  counter.textContent = "(" + translate("bulk_selected_count")
    .replace("{count}", selected)
    .replace("{total}", checkboxes.length) + ")";
  selectAll.checked = checkboxes.length > 0 && selected === checkboxes.length;
  selectAll.indeterminate = selected > 0 && selected < checkboxes.length;
  updateBulkApplyState();
}

function updateBulkApplyState() {
  const apply = document.querySelector("#bulk-apply");
  if (!apply) return;
  const selected = visibleBulkCheckboxes().some((checkbox) => checkbox.checked);
  const action = document.querySelector("#bulk-action").value;
  apply.disabled = !selected || action === "";
}

function updateBulkActionValue() {
  const action = document.querySelector("#bulk-action").value;
  document.querySelector("#bulk-notify-days").hidden = action !== "set_notify_days";
  document.querySelector("#bulk-category").hidden = action !== "set_category";
  document.querySelector("#bulk-payment-method").hidden = action !== "set_payment_method";
  updateBulkApplyState();
}

function applyBulkAction() {
  const ids = visibleBulkCheckboxes()
    .filter((checkbox) => checkbox.checked)
    .map((checkbox) => parseInt(checkbox.value));
  const action = document.querySelector("#bulk-action").value;

  if (ids.length === 0) {
    showErrorMessage(translate("no_incomes_selected"));
    return;
  }
  if (action === "") {
    showErrorMessage(translate("select_action"));
    return;
  }
  if (action === "delete" && !confirm(translate("confirm_bulk_delete_income").replace("{count}", ids.length))) {
    return;
  }

  const values = {
    set_notify_days: "#bulk-notify-days",
    set_category: "#bulk-category",
    set_payment_method: "#bulk-payment-method",
  };
  const value = values[action] ? parseInt(document.querySelector(values[action]).value) : null;

  fetch("endpoints/incomes/bulkedit.php", {
    method: "POST",
    headers: {
      "Content-Type": "application/json",
      "X-CSRF-Token": window.csrfToken,
    },
    body: JSON.stringify({ ids: ids, action: action, value: value }),
  })
    .then((response) => {
      if (!response.ok) throw new Error(translate("network_response_error"));
      return response.json();
    })
    .then((data) => {
      if (data.success) {
        showSuccessMessage(translate("bulk_action_success").replace("{count}", data.count));
        toggleBulkMode();
        fetchIncomes(null, null, "bulk");
      } else {
        showErrorMessage(data.message || translate("error_bulk_action"));
      }
    })
    .catch((error) => {
      showErrorMessage(error.message || translate("error_bulk_action"));
    });
}

document.addEventListener("DOMContentLoaded", function () {
  const listEl = document.querySelector("#subscriptions");
  if (!listEl) return;

  listEl.addEventListener("click", function (event) {
    if (!listEl.classList.contains("bulk-mode") || event.target.closest(".bulk-select")) {
      return;
    }
    const container = event.target.closest(".subscription-container");
    if (!container) return;
    event.preventDefault();
    event.stopPropagation();
    const checkbox = container.querySelector(".bulk-select-checkbox");
    checkbox.checked = !checkbox.checked;
    updateBulkSelection();
  }, true);
});
