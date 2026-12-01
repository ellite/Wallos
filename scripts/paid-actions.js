// Shared by subscriptions, income, dashboard and calendar details popups.
function refreshPaidSubscription(id, event, action) {
  if (typeof fetchSubscriptions === "function") {
    fetchSubscriptions(id, event, action);
  } else {
    window.location.reload();
  }
}

function refreshReceivedIncome(id, event, action) {
  if (typeof fetchIncomes === "function") {
    fetchIncomes(id, event, action);
  } else {
    window.location.reload();
  }
}

function markAsPaid(event, id) {
  event.stopPropagation();
  event.preventDefault();

  fetch("endpoints/subscription/mark_paid.php", {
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
        refreshPaidSubscription(data.id, event, "mark_paid");
        showSuccessMessage(decodeURI(data.message));
      } else {
        showErrorMessage(data.message || translate("error"));
      }
    })
    .catch((error) => {
      showErrorMessage(error.message || translate("error"));
    });
}

function unmarkPaid(event, id) {
  event.stopPropagation();
  event.preventDefault();

  fetch("endpoints/subscription/unmark_paid.php", {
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
        refreshPaidSubscription(data.id, event, "unmark_paid");
        showSuccessMessage(decodeURI(data.message));
      } else {
        showErrorMessage(data.message || translate("error"));
      }
    })
    .catch((error) => {
      showErrorMessage(error.message || translate("error"));
    });
}

function markIncomeReceived(event, id) {
  event.stopPropagation();
  event.preventDefault();

  fetch("endpoints/income/mark_received.php", {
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
        refreshReceivedIncome(data.id, event, "mark_received");
        showSuccessMessage(decodeURI(data.message));
      } else {
        showErrorMessage(data.message || translate("error"));
      }
    })
    .catch((error) => {
      showErrorMessage(error.message || translate("error"));
    });
}

function unmarkIncomeReceived(event, id) {
  event.stopPropagation();
  event.preventDefault();

  fetch("endpoints/income/unmark_received.php", {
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
        refreshReceivedIncome(data.id, event, "unmark_received");
        showSuccessMessage(decodeURI(data.message));
      } else {
        showErrorMessage(data.message || translate("error"));
      }
    })
    .catch((error) => {
      showErrorMessage(error.message || translate("error"));
    });
}

function renewIncomeAction(event, id) {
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
        refreshReceivedIncome(data.id || id, event, "renew");
        showSuccessMessage(decodeURI(data.message));
      } else {
        showErrorMessage(data.message || translate("error"));
      }
    })
    .catch((error) => {
      showErrorMessage(error.message || translate("error"));
    });
}
