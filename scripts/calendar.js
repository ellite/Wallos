function nextMonth(currentMonth, currentYear) {
  let nextMonth = currentMonth + 1;
  let nextYear = currentYear;
  if (nextMonth > 12) {
    nextMonth = 1;
    nextYear += 1;
  }
  window.location.href = `calendar.php?month=${nextMonth}&year=${nextYear}`;
}

function prevMonth(currentMonth, currentYear) {
  let prevMonth = currentMonth - 1;
  let prevYear = currentYear;
  if (prevMonth < 1) {
    prevMonth = 12;
    prevYear -= 1;
  }
  window.location.href = `calendar.php?month=${prevMonth}&year=${prevYear}`;
}

// The period view walks by offset from the current pay period; the month view
// keeps its own month/year navigation below.
function nextPeriod(currentOffset) {
  window.location.href = `calendar.php?period=${currentOffset + 1}`;
}

function prevPeriod(currentOffset) {
  window.location.href = `calendar.php?period=${currentOffset - 1}`;
}

function currentPeriod() {
  window.location.href = `calendar.php`;
}

function currentMoth() {
    window.location.href = `calendar.php`;
}

function showExportPopup() {
  // Leave out ?month=, ?year= and ?period=, or the link gets a second "?".
  const host = window.location.href.split(/[?#]/)[0];
  const apiPath = "api/subscriptions/get_ical_feed.php";
  const icalToken = document.getElementById('icalToken').value;
  const queryParams = `?token=${encodeURIComponent(icalToken)}`;
  const fullUrl = host.replace('calendar.php', apiPath) + queryParams;
  document.getElementById('iCalendarUrl').value = fullUrl;
  document.getElementById('subscriptions_calendar').classList.add('is-open');
}

function closePopup() {
  document.getElementById('subscriptions_calendar').classList.remove('is-open');
}

function copyToClipboard() {
  const urlField = document.getElementById('iCalendarUrl');
  urlField.select();
  urlField.setSelectionRange(0, 99999); // For mobile devices
  navigator.clipboard.writeText(urlField.value)
      .then(() => {
          showSuccessMessage(translate('copied_to_clipboard'));
      })
      .catch(() => {
          showErrorMessage(translate('unknown_error'));
      });
}