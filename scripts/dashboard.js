document.addEventListener("DOMContentLoaded", function () {
  function updateAiRecommendationNumbers() {
    document.querySelectorAll(".ai-recommendation-item").forEach(function (item, index) {
      const numberSpan = item.querySelector(".ai-recommendation-header h3 > span");
      if (numberSpan) {
        numberSpan.textContent = `${index + 1}. `;
      }
    });
  }

  document.querySelectorAll(".ai-recommendation-item").forEach(function (item) {
    item.addEventListener("click", function () {
      item.classList.toggle("expanded");
    });
  });

  document.querySelectorAll(".delete-ai-recommendation").forEach(function (el) {
    el.addEventListener("click", function (e) {
      e.preventDefault();
      e.stopPropagation();

      const item = el.closest(".ai-recommendation-item");
      const id = item.getAttribute("data-id");

      fetch("endpoints/ai/delete_recommendation.php", {
        method: "POST",
        headers: {
          "Content-Type": "application/json",
          "X-CSRF-Token": window.csrfToken,
        },
        body: JSON.stringify({ id: id }),
      })
        .then(res => res.json())
        .then(data => {
          if (data.success) {
            item.remove();
            updateAiRecommendationNumbers();
            showSuccessMessage(translate("success"));
          } else {
            showErrorMessage(data.message || translate("failed_delete_ai_recommendation"));
          }
        })
        .catch(error => {
          console.error(error);
          showErrorMessage(translate("unknown_error"));
        });
    });
  });

});


document.addEventListener("DOMContentLoaded", function () {
  const edit = document.getElementById("edit-dashboard-widgets");
  const form = document.getElementById("dashboard-widget-editor");
  if (!edit || !form) return;

  const list = form.querySelector(".dashboard-widget-list");
  const fields = form.querySelector("fieldset");
  const cancel = form.querySelector("[data-cancel]");
  const save = form.querySelector('[type="submit"]');
  const status = form.querySelector('[role="status"]');
  const savedOrder = Array.from(list.children);

  function updateMoveButtons() {
    for (const row of list.children) {
      row.querySelector('[data-move="up"]').setAttribute("aria-disabled", !row.previousElementSibling);
      row.querySelector('[data-move="down"]').setAttribute("aria-disabled", !row.nextElementSibling);
    }
  }

  function announcePosition(row) {
    const widgets = Array.from(list.children);
    const values = {
      widget: row.querySelector("label").textContent,
      position: widgets.indexOf(row) + 1,
      total: widgets.length,
    };
    status.textContent = status.dataset.announcement.replace(/\{(widget|position|total)\}/g, (_, name) => values[name]);
  }

  const sortable = window.Sortable ? window.Sortable.create(list, {
    handle: ".drag-icon",
    ghostClass: "sortable-ghost",
    delay: 180,
    delayOnTouchOnly: true,
    touchStartThreshold: 5,
    onEnd: function (event) {
      updateMoveButtons();
      if (event.oldIndex !== event.newIndex) announcePosition(event.item);
    },
  }) : null;
  if (sortable) {
    list.querySelectorAll(".drag-icon").forEach(handle => { handle.hidden = false; });
  }

  function closeEditor() {
    form.hidden = true;
    edit.setAttribute("aria-expanded", "false");
    edit.focus();
  }

  edit.addEventListener("click", function () {
    if (!form.hidden) {
      closeEditor();
      return;
    }
    // Browsers can restore a draft's checked state during history navigation.
    list.append(...savedOrder);
    form.reset();
    status.textContent = "";
    updateMoveButtons();
    form.hidden = false;
    edit.setAttribute("aria-expanded", "true");
    list.querySelector('input[type="checkbox"]').focus();
  });
  cancel.addEventListener("click", closeEditor);
  window.addEventListener("pageshow", function (event) {
    if (event.persisted && !form.hidden) closeEditor();
  });
  list.addEventListener("click", function (event) {
    const button = event.target.closest("[data-move]");
    if (!button || button.getAttribute("aria-disabled") === "true") return;

    const row = button.closest("[data-widget-id]");
    if (button.dataset.move === "up") {
      row.previousElementSibling.before(row);
    } else {
      row.nextElementSibling.after(row);
    }
    updateMoveButtons();
    button.focus();
    announcePosition(row);
  });

  form.addEventListener("submit", async function (event) {
    event.preventDefault();
    if (fields.disabled) return;

    const widgets = Array.from(list.children, row => ({
      widget_id: row.dataset.widgetId,
      enabled: row.querySelector('input[type="checkbox"]').checked,
    }));
    fields.disabled = true;
    edit.disabled = true;
    sortable?.option("disabled", true);

    try {
      const response = await fetch("endpoints/settings/dashboard_widgets.php", {
        method: "POST",
        headers: {
          "Content-Type": "application/json",
          "X-CSRF-Token": window.csrfToken,
        },
        body: JSON.stringify({ widgets }),
      });
      const data = await response.json();
      if (response.ok && data.success) {
        window.location.reload();
        return;
      }
      showErrorMessage(data.message || form.dataset.saveError);
    } catch {
      showErrorMessage(form.dataset.saveError);
    }

    fields.disabled = false;
    edit.disabled = false;
    sortable?.option("disabled", false);
    save.focus();
  });

  edit.hidden = false;
});
