<?php
use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\SMTP;
use PHPMailer\PHPMailer\Exception;

require_once 'validate.php';
require_once __DIR__ . '/../../includes/connect_endpoint_crontabs.php';
require_once __DIR__ . '/../../includes/ssrf_helper.php';
require_once __DIR__ . '/../../includes/webhook_helper.php';
require_once __DIR__ . '/../../includes/webpush_helper.php';
require_once __DIR__ . '/../../includes/instance_config.php';

require __DIR__ . '/../../libs/PHPMailer/PHPMailer.php';
require __DIR__ . '/../../libs/PHPMailer/SMTP.php';
require __DIR__ . '/../../libs/PHPMailer/Exception.php';

require __DIR__ . '/../../includes/currency_formatter.php';
require __DIR__ . '/../../includes/budget_period_calculations.php';

require 'settimezone.php';
require_once __DIR__ . '/../../includes/webhook_headers.php';
require_once __DIR__ . '/../../includes/subscription_payers.php';
require_once __DIR__ . '/../../includes/subscription_categories.php';
require_once __DIR__ . '/../../includes/income_payers.php';
require_once __DIR__ . '/../../includes/income_categories.php';
require_once __DIR__ . '/../../includes/upcoming_incomes.php';

if (php_sapi_name() == 'cli') {
    $date = new DateTime('now');
    echo "\n" . $date->format('Y-m-d') . " " . $date->format('H:i:s') . "<br />\n";
} else {
    echo "On Timezone: " . date_default_timezone_get() . "<br /><br />";
}

// Get all user ids
$query = "SELECT id, username, language FROM user";
$stmt = $db->prepare($query);
$usersToNotify = $stmt->execute();
$periodSummaryColumnCheck = $db->query("SELECT * FROM pragma_table_info('notification_settings') WHERE name='period_summary_at_period_start'");
$hasPeriodSummaryColumn = $periodSummaryColumnCheck && $periodSummaryColumnCheck->fetchArray(SQLITE3_ASSOC);

function getDaysText($days)
{
    global $i18n;
    if ($days == 0) {
        return translate('notification_due_today', $i18n);
    } elseif ($days == 1) {
        return translate('notification_due_tomorrow', $i18n);
    } else {
        return sprintf(translate('notification_due_in_days', $i18n), $days);
    }
}

function formatPrice($price, $currencyCode, $currencySymbol)
{
    $formattedPrice = CurrencyFormatter::format($price, $currencyCode);

    if (strpos($formattedPrice, $currencyCode) !== false) {
        $formattedPrice = str_replace($currencyCode, $currencySymbol . ' ', $formattedPrice);
        $formattedPrice = preg_replace('/\s+/', ' ', $formattedPrice);
    }

    return $formattedPrice;
}

function buildNotificationMessage($name, $perUser, $periodSummaryLine, $includePeriodSummary)
{
    global $i18n;

    if (empty($perUser) && !$includePeriodSummary) {
        return "";
    }

    if (empty($perUser)) {
        return ($name ? $name . ", " : "") . $periodSummaryLine . "\n";
    }

    $expenses = array_values(array_filter($perUser, fn($item) => empty($item['is_income'])));
    $incomes = array_values(array_filter($perUser, fn($item) => !empty($item['is_income'])));

    $sections = [];

    if (!empty($expenses)) {
        $expenseMsg = $name
            ? sprintf(translate('notification_renewals_intro_named', $i18n), $name) . "\n"
            : translate('notification_renewals_intro', $i18n) . "\n";
        foreach ($expenses as $subscription) {
            $dayText = getDaysText($subscription['days']);
            $expenseMsg .= sprintf(
                translate('notification_subscription_line', $i18n),
                $subscription['name'],
                $subscription['formatted_price'],
                $dayText
            ) . "\n";
        }
        $sections[] = rtrim($expenseMsg, "\n");
    }

    if (!empty($incomes)) {
        $incomeMsg = ($name && empty($expenses))
            ? sprintf(translate('notification_income_intro_named', $i18n), $name) . "\n"
            : translate('notification_income_intro', $i18n) . "\n";
        foreach ($incomes as $income) {
            $dayText = getDaysText($income['days']);
            $incomeMsg .= sprintf(
                translate('notification_subscription_line', $i18n),
                $income['name'],
                $income['formatted_price'],
                $dayText
            ) . "\n";
        }
        $sections[] = rtrim($incomeMsg, "\n");
    }

    $message = implode("\n\n", $sections) . "\n";

    if ($includePeriodSummary) {
        $message .= "\n" . $periodSummaryLine . "\n";
    }

    return $message;
}

while ($userToNotify = $usersToNotify->fetchArray(SQLITE3_ASSOC)) {
    $userId = $userToNotify['id'];

    // Load the recipient's own language so notifications are translated per user.
    // The cron context has no session, so $i18n would otherwise stay English for
    // everyone regardless of each user's configured language. See #867.
    $userLanguage = resolve_language($userToNotify['language'] ?? 'en');
    require __DIR__ . '/../../includes/i18n/' . $userLanguage . '.php';
    if (php_sapi_name() !== 'cli') {
        echo "For user: " . $userToNotify['username'] . "<br /><br />";
    }

    $days = 1;
    $periodSummaryAtPeriodStart = 0;
    $emailNotificationsEnabled = false;
    $gotifyNotificationsEnabled = false;
    $telegramNotificationsEnabled = false;
    $webhookNotificationsEnabled = false;
    $pushoverNotificationsEnabled = false;
    $pushplusNotificationsEnabled = false;
    $mattermostNotificationsEnabled = false;
    $discordNotificationsEnabled = false;
    $ntfyNotificationsEnabled = false;
    $serverchanNotificationsEnabled = false;
    $pushNotificationsEnabled = false;

    // Get notification settings (how many days before the subscription ends should the notification be sent)
    $query = $hasPeriodSummaryColumn
        ? "SELECT days, period_summary_at_period_start FROM notification_settings WHERE user_id = :userId"
        : "SELECT days FROM notification_settings WHERE user_id = :userId";
    $stmt = $db->prepare($query);
    $stmt->bindValue(':userId', $userId, SQLITE3_INTEGER);
    $result = $stmt->execute();

    if ($row = $result->fetchArray(SQLITE3_ASSOC)) {
        $days = $row['days'];
        if ($hasPeriodSummaryColumn) {
            $periodSummaryAtPeriodStart = (int) ($row['period_summary_at_period_start'] ?? 0);
        }
    }

    // Check if email notifications are enabled and get the settings
    $query = "SELECT * FROM email_notifications WHERE user_id = :userId";
    $stmt = $db->prepare($query);
    $stmt->bindValue(':userId', $userId, SQLITE3_INTEGER);
    $result = $stmt->execute();

    if ($row = $result->fetchArray(SQLITE3_ASSOC)) {
        $emailNotificationsEnabled = $row['enabled'];
        $email['smtpAddress'] = $row["smtp_address"];
        $email['smtpPort'] = $row["smtp_port"];
        $email['encryption'] = $row["encryption"];
        $email['smtpUsername'] = $row["smtp_username"];
        $email['smtpPassword'] = $row["smtp_password"];
        $email['fromEmail'] = $row["from_email"] ? $row["from_email"] : "wallos@wallosapp.com";
        $email['otherEmails'] = $row["other_emails"];
    }

    // Check if Discord notifications are enabled and get the settings
    $query = "SELECT * FROM discord_notifications WHERE user_id = :userId";
    $stmt = $db->prepare($query);
    $stmt->bindValue(':userId', $userId, SQLITE3_INTEGER);
    $result = $stmt->execute();

    if ($row = $result->fetchArray(SQLITE3_ASSOC)) {
        $discordNotificationsEnabled = $row['enabled'];
        $discord['webhook_url'] = $row["webhook_url"];
        $discord['bot_username'] = $row["bot_username"];
        $discord['bot_avatar_url'] = $row["bot_avatar_url"];
    }

    // Check if Gotify notifications are enabled and get the settings
    $query = "SELECT * FROM gotify_notifications WHERE user_id = :userId";
    $stmt = $db->prepare($query);
    $stmt->bindValue(':userId', $userId, SQLITE3_INTEGER);
    $result = $stmt->execute();

    $gotify = [];

    if ($row = $result->fetchArray(SQLITE3_ASSOC)) {
        $gotifyNotificationsEnabled = $row['enabled'];
        // The instance server when this account has none of its own. Resolved
        // here, before the SSRF check below reads the address. The token stays
        // the account's own.
        $gotify['serverUrl'] = wallos_gotify_server($db, $row["url"]);
        $gotify['appToken'] = $row["token"];
        $gotify['ignore_ssl'] = $row["ignore_ssl"];
    }

    // Check if Telegram notifications are enabled and get the settings
    $query = "SELECT * FROM telegram_notifications WHERE user_id = :userId";
    $stmt = $db->prepare($query);
    $stmt->bindValue(':userId', $userId, SQLITE3_INTEGER);
    $result = $stmt->execute();

    if ($row = $result->fetchArray(SQLITE3_ASSOC)) {
        $telegramNotificationsEnabled = $row['enabled'];
        // The instance bot when this account has no token of its own.
        $telegram['botToken'] = wallos_telegram_bot_token($db, $row["bot_token"]);
        $telegram['chatId'] = $row["chat_id"];
    }
    // Check if PushPlus notifications are enabled and get the settings
    $query = "SELECT * FROM pushplus_notifications WHERE user_id = :userId";
    $stmt = $db->prepare($query);
    $stmt->bindValue(':userId', $userId, SQLITE3_INTEGER);
    $result = $stmt->execute();

    if ($row = $result->fetchArray(SQLITE3_ASSOC)) {
        $pushplusNotificationsEnabled = $row['enabled'];
        $pushplus['token'] = $row["token"];
    }
    // Check if Mattermost notifications are enabled and get the settings
    $query = "SELECT * FROM mattermost_notifications WHERE user_id = :userID";
    $stmt = $db->prepare($query);
    $stmt->bindValue(':userID', $userId, SQLITE3_INTEGER);
    $result = $stmt->execute();

    if ($row = $result->fetchArray(SQLITE3_ASSOC)) {
        $mattermostNotificationsEnabled = $row['enabled'];
        $mattermost['webhook_url'] = $row['webhook_url'];
        $mattermost['bot_username'] = $row['bot_username'];
        $mattermost['bot_icon_emoji'] = $row['bot_icon_emoji'];
    }

    // Check if Pushover notifications are enabled and get the settings
    $query = "SELECT * FROM pushover_notifications WHERE user_id = :userId";
    $stmt = $db->prepare($query);
    $stmt->bindValue(':userId', $userId, SQLITE3_INTEGER);
    $result = $stmt->execute();

    if ($row = $result->fetchArray(SQLITE3_ASSOC)) {
        $pushoverNotificationsEnabled = $row['enabled'];
        $pushover['user_key'] = $row["user_key"];
        // The instance application when this account has no token of its own.
        // The user key stays the account's own.
        $pushover['token'] = wallos_pushover_token($db, $row["token"]);
    }

    // Check if Ntfy notifications are enabled and get the settings
    $query = "SELECT * FROM ntfy_notifications WHERE user_id = :userId";
    $stmt = $db->prepare($query);
    $stmt->bindValue(':userId', $userId, SQLITE3_INTEGER);
    $result = $stmt->execute();

    if ($row = $result->fetchArray(SQLITE3_ASSOC)) {
        $ntfyNotificationsEnabled = $row['enabled'];
        // The instance server when this account has none of its own. Resolved
        // here, before the SSRF check below reads the host.
        $ntfySettings = wallos_ntfy_settings($db, $row["host"], $row["headers"]);
        $ntfy['host'] = $ntfySettings['host'];
        $ntfy['topic'] = $row["topic"];
        $ntfy['headers'] = $ntfySettings['headers'];
        $ntfy['ignore_ssl'] = $row["ignore_ssl"];
    }

    // Check if Webhook notifications are enabled and get the settings
    $query = "SELECT * FROM webhook_notifications WHERE user_id = :userId";
    $stmt = $db->prepare($query);
    $stmt->bindValue(':userId', $userId, SQLITE3_INTEGER);
    $result = $stmt->execute();

    if ($row = $result->fetchArray(SQLITE3_ASSOC)) {
        $webhookNotificationsEnabled = $row['enabled'];
        $webhook['url'] = $row["url"];
        $webhook['request_method'] = $row["request_method"];
        $webhook['headers'] = $row["headers"];
        $webhook['payload'] = $row["payload"];
        $webhook['ignore_ssl'] = $row["ignore_ssl"];
    }

    // Check if Serverchan notifications are enabled and get the settings
    $query = "SELECT * FROM serverchan_notifications WHERE user_id = :userId";
    $stmt = $db->prepare($query);
    $stmt->bindValue(':userId', $userId, SQLITE3_INTEGER);
    $result = $stmt->execute();

    if ($row = $result->fetchArray(SQLITE3_ASSOC)) {
        $serverchanNotificationsEnabled = $row['enabled'];
        $serverchan['sendkey'] = $row['sendkey'];
    }

    // Check if Push notifications are enabled and get the registered devices
    $query = "SELECT * FROM push_notifications WHERE user_id = :userId";
    $stmt = $db->prepare($query);
    $stmt->bindValue(':userId', $userId, SQLITE3_INTEGER);
    $result = $stmt->execute();

    $pushSubscriptions = [];

    if ($row = $result->fetchArray(SQLITE3_ASSOC)) {
        $pushNotificationsEnabled = $row['enabled'];
    }

    if ($pushNotificationsEnabled) {
        $query = "SELECT id, endpoint, p256dh, auth FROM push_subscriptions WHERE user_id = :userId";
        $stmt = $db->prepare($query);
        $stmt->bindValue(':userId', $userId, SQLITE3_INTEGER);
        $result = $stmt->execute();

        while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
            $pushSubscriptions[] = $row;
        }

        // No point running the rest of this channel's setup - the VAPID
        // keypair, the admin row for the JWT subject - for an account that
        // enabled push but has not actually registered a device yet.
        if (empty($pushSubscriptions)) {
            $pushNotificationsEnabled = false;
        }
    }

    $notificationsEnabled = $emailNotificationsEnabled || $gotifyNotificationsEnabled || $telegramNotificationsEnabled ||
        $webhookNotificationsEnabled || $pushoverNotificationsEnabled || $discordNotificationsEnabled || $pushplusNotificationsEnabled ||
        $mattermostNotificationsEnabled || $ntfyNotificationsEnabled || $serverchanNotificationsEnabled || $pushNotificationsEnabled;

    // If no notifications are enabled, no need to run
    if (!$notificationsEnabled) {
        if (php_sapi_name() !== 'cli') {
            echo "Notifications are disabled. No need to run.<br />";
        }
        continue;
    } else {
        // Get all currencies
        $currencies = array();
        $query = "SELECT * FROM currencies WHERE user_id = :userId";
        $stmt = $db->prepare($query);
        $stmt->bindValue(':userId', $userId, SQLITE3_INTEGER);
        $result = $stmt->execute();

        while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
            $currencies[$row['id']] = $row;
        }

        // Get all household members
        $query = "SELECT * FROM household WHERE user_id = :userId";
        $stmt = $db->prepare($query);
        $stmt->bindValue(':userId', $userId, SQLITE3_INTEGER);
        $resultHousehold = $stmt->execute();

        $household = [];
        while ($rowHousehold = $resultHousehold->fetchArray(SQLITE3_ASSOC)) {
            $household[$rowHousehold['id']] = $rowHousehold;
        }

        // Get all categories
        $query = "SELECT * FROM categories WHERE user_id = :userId";
        $stmt = $db->prepare($query);
        $stmt->bindValue(':userId', $userId, SQLITE3_INTEGER);
        $resultCategories = $stmt->execute();

        $categories = [];
        while ($rowCategory = $resultCategories->fetchArray(SQLITE3_ASSOC)) {
            $categories[$rowCategory['id']] = $rowCategory;
        }

        $currentDate = new DateTime('now');

        $query = "SELECT main_currency, period_budget, budget_period_type, budget_period_anchor_date, budget_period_second_day FROM user WHERE id = :userId";
        $stmt = $db->prepare($query);
        $stmt->bindValue(':userId', $userId, SQLITE3_INTEGER);
        $result = $stmt->execute();
        $userBudgetConfig = $result->fetchArray(SQLITE3_ASSOC);

        $mainCurrencyId = $userBudgetConfig['main_currency'];
        $budgetPeriodType = sanitizeBudgetPeriodType($userBudgetConfig['budget_period_type'] ?? 'monthly');
        $budgetPeriodAnchorDate = sanitizeBudgetAnchorDate($userBudgetConfig['budget_period_anchor_date'] ?? getDefaultBudgetAnchorDate());
        $budgetPeriodSecondDay = sanitizeBudgetSecondDay($userBudgetConfig['budget_period_second_day'] ?? 16);
        $activeBudgetPeriod = getActiveBudgetPeriod($currentDate, $budgetPeriodType, $budgetPeriodAnchorDate, $budgetPeriodSecondDay);
        $isPeriodStart = $activeBudgetPeriod['start']->format('Y-m-d') === $currentDate->format('Y-m-d');

        $query = "SELECT price, currency_id, next_payment, cycle, frequency, inactive, auto_renew FROM subscriptions WHERE user_id = :userId AND inactive = 0";
        $stmt = $db->prepare($query);
        $stmt->bindValue(':userId', $userId, SQLITE3_INTEGER);
        $result = $stmt->execute();
        $periodSubscriptions = [];
        while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
            $periodSubscriptions[] = $row;
        }

        $amountNeededThisPeriod = computeAmountNeededInPeriod($periodSubscriptions, $currentDate, $activeBudgetPeriod['end'], $db, $userId);
        $mainCurrencyCode = $currencies[$mainCurrencyId]['code'] ?? 'USD';
        $mainCurrencySymbol = $currencies[$mainCurrencyId]['symbol'] ?? '$';
        $periodSummaryLine = translate('amount_for_pay_period', $i18n) . ": " . formatPrice($amountNeededThisPeriod, $mainCurrencyCode, $mainCurrencySymbol);

        if (!empty($userBudgetConfig['period_budget']) && $userBudgetConfig['period_budget'] > 0) {
            $remaining = max(0, $userBudgetConfig['period_budget'] - $amountNeededThisPeriod);
            $periodSummaryLine .= " | " . translate('remaining', $i18n) . ": " . formatPrice($remaining, $mainCurrencyCode, $mainCurrencySymbol);
        }

        $sendPeriodStartSummaryOnly = $periodSummaryAtPeriodStart === 1 && $isPeriodStart;

        $query = "SELECT * FROM subscriptions WHERE user_id = :user_id AND notify = :notify AND inactive = :inactive ORDER BY payer_user_id ASC";
        $stmt = $db->prepare($query);
        $stmt->bindValue(':user_id', $userId, SQLITE3_INTEGER);
        $stmt->bindValue(':notify', 1, SQLITE3_INTEGER);
        $stmt->bindValue(':inactive', 0, SQLITE3_INTEGER);
        $resultSubscriptions = $stmt->execute();

        $notify = [];
        $notifyOtherPayers = [];
        $i = 0;
        while ($rowSubscription = $resultSubscriptions->fetchArray(SQLITE3_ASSOC)) {
            if ($rowSubscription['notify_days_before'] !== -1) {
                $daysToCompare = $rowSubscription['notify_days_before'];
            } else {
                $daysToCompare = $days;
            }
            $nextPaymentDate = new DateTime($rowSubscription['next_payment']);

            $difference = $currentDate->diff($nextPaymentDate)->days;
            if ($nextPaymentDate > $currentDate) {
                $difference += 1;
            }

            if ($difference === $daysToCompare && $nextPaymentDate->format('Y-m-d') >= $currentDate->format('Y-m-d')) {
                $allPayerIds = getPayersBySubscription($db, [$rowSubscription])[$rowSubscription['id']] ?? [];
                echo "Subscription: " . $rowSubscription['name'] . "<br />";
                echo "Next payment date: " . $nextPaymentDate->format('Y-m-d') . "<br />";
                echo "Current date: " . $currentDate->format('Y-m-d') . "<br />";
                echo "Difference: " . $difference . "<br /><br />";
                $entry = [
                    'name' => html_entity_decode($rowSubscription['name'], ENT_QUOTES, 'UTF-8'),
                    'price' => $rowSubscription['price'] . $currencies[$rowSubscription['currency_id']]['symbol'],
                    'currency' => $currencies[$rowSubscription['currency_id']]['name'],
                    'currency_symbol' => $currencies[$rowSubscription['currency_id']]['symbol'],
                    'formatted_price' => formatPrice($rowSubscription['price'], $currencies[$rowSubscription['currency_id']]['code'], $currencies[$rowSubscription['currency_id']]['symbol']),
                    'category' => payerNamesLabel(getCategoriesBySubscription($db, [$rowSubscription])[$rowSubscription['id']] ?? [], array_map(fn($category) => $category['name'], $categories)) ?: $categories[$rowSubscription['category_id']]['name'],
                    'payer' => payerNamesLabel($allPayerIds, array_map(fn($member) => $member['name'], $household)) ?: $household[$rowSubscription['payer_user_id']]['name'],
                    'date' => $rowSubscription['next_payment'],
                    'days' => $daysToCompare,
                    'url' => $rowSubscription['url'],
                    'notes' => $rowSubscription['notes'],
                ];
                // Every channel hears about it once, under the primary payer.
                // Email goes to each payer on their own address, see $notifyEmail.
                $notify[$rowSubscription['payer_user_id']][$i] = $entry;
                foreach ($allPayerIds as $extraPayerId) {
                    if ($extraPayerId != $rowSubscription['payer_user_id']) {
                        $notifyOtherPayers[$extraPayerId][$i] = $entry;
                    }
                }
                $i++;
            }
        }

        // Also gather upcoming expected income notifications
        $incomeTableExists = (bool) $db->querySingle("SELECT COUNT(*) FROM sqlite_master WHERE type='table' AND name='incomes'");
        if ($incomeTableExists) {
            $incQuery = "SELECT * FROM incomes WHERE user_id = :user_id AND notify = :notify AND inactive = :inactive ORDER BY payer_user_id ASC";
            $incStmt = $db->prepare($incQuery);
            $incStmt->bindValue(':user_id', $userId, SQLITE3_INTEGER);
            $incStmt->bindValue(':notify', 1, SQLITE3_INTEGER);
            $incStmt->bindValue(':inactive', 0, SQLITE3_INTEGER);
            $resultIncomes = $incStmt->execute();

            while ($resultIncomes && ($rowIncome = $resultIncomes->fetchArray(SQLITE3_ASSOC))) {
                if ((int) $rowIncome['cycle'] === 5 && isIncomeReceived($rowIncome['paid_at'] ?? null, $rowIncome['cycle'], $rowIncome['frequency'], $rowIncome['next_payment'], $rowIncome['auto_renew'] ?? 1)) {
                    continue;
                }
                $daysToCompare = $rowIncome['notify_days_before'] !== -1 ? $rowIncome['notify_days_before'] : $days;
                $nextIncomeDate = new DateTime($rowIncome['next_payment']);
                $difference = $currentDate->diff($nextIncomeDate)->days;
                if ($nextIncomeDate > $currentDate) {
                    $difference += 1;
                }

                if ($difference === $daysToCompare && $nextIncomeDate->format('Y-m-d') >= $currentDate->format('Y-m-d')) {
                    $allIncomePayerIds = getPayersByIncome($db, [$rowIncome])[$rowIncome['id']] ?? [];
                    $primaryPayerId = $rowIncome['payer_user_id'] ?: array_key_first($household);
                    $entry = [
                        'is_income' => true,
                        'name' => html_entity_decode($rowIncome['name'], ENT_QUOTES, 'UTF-8'),
                        'price' => '+' . $rowIncome['price'] . ($currencies[$rowIncome['currency_id']]['symbol'] ?? ''),
                        'currency' => $currencies[$rowIncome['currency_id']]['name'] ?? '',
                        'currency_symbol' => $currencies[$rowIncome['currency_id']]['symbol'] ?? '',
                        'formatted_price' => '+' . formatPrice($rowIncome['price'], $currencies[$rowIncome['currency_id']]['code'], $currencies[$rowIncome['currency_id']]['symbol']),
                        'category' => payerNamesLabel(getCategoriesByIncome($db, [$rowIncome])[$rowIncome['id']] ?? [], array_map(fn($category) => $category['name'], $categories)) ?: ($categories[$rowIncome['category_id']]['name'] ?? ''),
                        'payer' => payerNamesLabel($allIncomePayerIds, array_map(fn($member) => $member['name'], $household)) ?: ($household[$primaryPayerId]['name'] ?? ''),
                        'date' => $rowIncome['next_payment'],
                        'days' => $daysToCompare,
                        'url' => $rowIncome['url'],
                        'notes' => $rowIncome['notes'],
                    ];

                    $notify[$primaryPayerId][$i] = $entry;
                    foreach ($allIncomePayerIds as $extraPayerId) {
                        if ($extraPayerId != $primaryPayerId) {
                            $notifyOtherPayers[$extraPayerId][$i] = $entry;
                        }
                    }
                    $i++;
                }
            }
        }

        if (empty($notify) && $sendPeriodStartSummaryOnly) {
            $defaultPayerUserId = array_key_first($household);
            if ($defaultPayerUserId !== null) {
                $notify[$defaultPayerUserId] = [];
            }
        }

        // Email reaches every payer, the other channels the primary one only
        $notifyEmail = $notify;
        foreach ($notifyOtherPayers as $payerId => $entries) {
            foreach ($entries as $index => $entry) {
                $notifyEmail[$payerId][$index] = $entry;
            }
        }

        if (!empty($notify)) {

            // Email notifications if enabled
            if ($emailNotificationsEnabled) {
                // Re-validate at send time: a save-time check alone is bypassable via
                // DNS rebinding between when the host was saved and when the cron fires.
                if (!validate_smtp_host($email['smtpAddress'], (int) $email['smtpPort'], $db)) {
                    echo "SSRF attempt detected for SMTP host. Email notifications not sent.<br />";
                } else {

                $stmt = $db->prepare('SELECT * FROM user WHERE id = :user_id');
                $stmt->bindValue(':user_id', $userId, SQLITE3_INTEGER);
                $result = $stmt->execute();
                $defaultUser = $result->fetchArray(SQLITE3_ASSOC);
                $defaultEmail = $defaultUser['email'];
                $defaultName = $defaultUser['username'];

                foreach ($notifyEmail as $payerUserId => $perUser) {
                    $message = buildNotificationMessage("", $perUser, $periodSummaryLine, $sendPeriodStartSummaryOnly);
                    if ($message === "") {
                        continue;
                    }

                    $smtpAuth = (isset($email["smtpUsername"]) && $email["smtpUsername"] != "") || (isset($email["smtpPassword"]) && $email["smtpPassword"] != "");

                    try {
                        $mail = new PHPMailer(true);
                        $mail->CharSet = "UTF-8";
                        $mail->isSMTP();
                        $mail->Timeout = 15;

                        $mail->Host = $email['smtpAddress'];
                        $mail->SMTPAuth = $smtpAuth;

                        if ($smtpAuth) {
                            $mail->Username = $email['smtpUsername'];
                            $mail->Password = $email['smtpPassword'];
                        }

                        if ($email['encryption'] != "none") {
                            $mail->SMTPSecure = $email['encryption'];
                        } else {
                            $mail->SMTPSecure = false;
                            $mail->SMTPAutoTLS = false;
                        }

                        $mail->Port = $email['smtpPort'];

                        $stmt = $db->prepare('SELECT * FROM household WHERE id = :id AND user_id = :ownerId');
                        $stmt->bindValue(':id', $payerUserId, SQLITE3_INTEGER);
                        $stmt->bindValue(':ownerId', $userId, SQLITE3_INTEGER);
                        $result = $stmt->execute();
                        $user = $result->fetchArray(SQLITE3_ASSOC);

                        // A payer without an address is skipped, except the primary
                        // ones, who have always fallen back to the account's email.
                        if (empty($user['email']) && isset($notifyOtherPayers[$payerUserId]) && !isset($notify[$payerUserId])) {
                            echo "No email set for " . ($user['name'] ?? $payerUserId) . ", skipped.<br />";
                            continue;
                        }

                        $emailaddress = !empty($user['email']) ? $user['email'] : $defaultEmail;
                        $name = !empty($user['name']) ? $user['name'] : $defaultName;

                        $mail->setFrom($email['fromEmail'], 'Wallos App');
                        $mail->addAddress($emailaddress, $name);

                        if (!empty($email['otherEmails'])) {
                            $list = explode(';', $email['otherEmails']);

                            // Avoid duplicate emails
                            $list = array_unique($list);
                            $list = array_filter($list, function ($value) use ($emailaddress) {
                                return $value !== $emailaddress;
                            });

                            foreach ($list as $value) {
                                $mail->addCC(trim($value));
                            }
                        }

                        $mail->Subject = translate('wallos_notification', $i18n);
                        $mail->Body = $message;

                        if ($mail->send()) {
                            echo "Email Notifications sent<br />";
                        } else {
                            error_log("Email notification failed for user " . (int) $userId . ".");
                            echo "Error sending email notifications.<br />";
                        }
                    } catch (Exception $e) {
                        // SMTP responses and exception messages may contain secrets.
                        error_log("Email notification failed for user " . (int) $userId . ".");
                        echo "Error sending email notifications.<br />";
                    }
                }
                }
            }

            // Discord notifications if enabled
            if ($discordNotificationsEnabled) {
                $ssrf = is_url_safe_for_ssrf($discord['webhook_url'], $db, $userId);
                if (!$ssrf) {
                    echo "SSRF attempt detected for Discord webhook URL. Notifications not sent.<br />";
                } else {
                    foreach ($notify as $payerUserId => $perUser) {
                        // Get name of user from household table
                        $stmt = $db->prepare('SELECT * FROM household WHERE id = :id AND user_id = :ownerId');
                        $stmt->bindValue(':id', $payerUserId, SQLITE3_INTEGER);
                        $stmt->bindValue(':ownerId', $userId, SQLITE3_INTEGER);
                        $result = $stmt->execute();
                        $user = $result->fetchArray(SQLITE3_ASSOC);

                        $title = translate('wallos_notification', $i18n);

                        $name = $user['name'] ?? "";
                        $message = buildNotificationMessage($name, $perUser, $periodSummaryLine, $sendPeriodStartSummaryOnly);
                        if ($message === "") {
                            continue;
                        }

                        $postfields = [
                            'content' => $message
                        ];

                        if (!empty($discord['bot_username'])) {
                            $postfields['username'] = $discord['bot_username'];
                        }

                        if (!empty($discord['bot_avatar_url'])) {
                            $postfields['avatar_url'] = $discord['bot_avatar_url'];
                        }

                        $ch = curl_init();

                        curl_setopt($ch, CURLOPT_URL, $discord['webhook_url']);
                        curl_setopt($ch, CURLOPT_POST, 1);
                        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($postfields));
                        curl_setopt($ch, CURLOPT_HTTPHEADER, [
                            'Content-Type: application/json'
                        ]);
                        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
                        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 5);
                        curl_setopt($ch, CURLOPT_TIMEOUT, 15);
                        curl_setopt($ch, CURLOPT_RESOLVE, ["{$ssrf['host']}:{$ssrf['port']}:{$ssrf['ip']}"]);

                        $response = curl_exec($ch);

                        if ($response === false) {
                            echo "Error sending notifications: " . curl_error($ch) . "<br />";
                        } else {
                            echo "Discord Notifications sent<br />";
                        }

                        unset($ch);
                    }
                }
            }

            // Gotify notifications if enabled
            if ($gotifyNotificationsEnabled) {
                $ssrf = is_url_safe_for_ssrf($gotify['serverUrl'], $db, $userId);
                if (!$ssrf) {
                    echo "SSRF attempt detected for Gotify server URL. Notifications not sent.<br />";
                } else {
                    foreach ($notify as $payerUserId => $perUser) {
                        // Get name of user from household table
                        $stmt = $db->prepare('SELECT * FROM household WHERE id = :id AND user_id = :ownerId');
                        $stmt->bindValue(':id', $payerUserId, SQLITE3_INTEGER);
                        $stmt->bindValue(':ownerId', $userId, SQLITE3_INTEGER);
                        $result = $stmt->execute();
                        $user = $result->fetchArray(SQLITE3_ASSOC);

                        $name = $user['name'] ?? "";
                        $message = buildNotificationMessage($name, $perUser, $periodSummaryLine, $sendPeriodStartSummaryOnly);
                        if ($message === "") {
                            continue;
                        }

                        $data = array(
                            'message' => $message,
                            'priority' => 5
                        );

                        $data_string = json_encode($data);

                        $ch = curl_init($gotify['serverUrl'] . '/message?token=' . $gotify['appToken']);
                        curl_setopt($ch, CURLOPT_CUSTOMREQUEST, "POST");
                        curl_setopt($ch, CURLOPT_POSTFIELDS, $data_string);
                        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
                        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 5);
                        curl_setopt($ch, CURLOPT_TIMEOUT, 15);
                        curl_setopt(
                            $ch,
                            CURLOPT_HTTPHEADER,
                            array(
                                'Content-Type: application/json',
                                'Content-Length: ' . strlen($data_string)
                            )
                        );

                        if ($gotify['ignore_ssl']) {
                            curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
                            curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, false);
                        }
                        curl_setopt($ch, CURLOPT_RESOLVE, ["{$ssrf['host']}:{$ssrf['port']}:{$ssrf['ip']}"]);

                        $result = curl_exec($ch);
                        if ($result === false) {
                            echo "Error sending notifications: " . curl_error($ch) . "<br />";
                        } else {
                            echo "Gotify Notifications sent<br />";
                        }

                        unset($ch);
                    }
                }
            }

            // Telegram notifications if enabled
            if ($telegramNotificationsEnabled) {
                foreach ($notify as $payerUserId => $perUser) {
                    // Get name of user from household table
                    $stmt = $db->prepare('SELECT * FROM household WHERE id = :id AND user_id = :ownerId');
                    $stmt->bindValue(':id', $payerUserId, SQLITE3_INTEGER);
                    $stmt->bindValue(':ownerId', $userId, SQLITE3_INTEGER);
                    $result = $stmt->execute();
                    $user = $result->fetchArray(SQLITE3_ASSOC);

                    if ($user['name']) {
                        $name = $user['name'];
                    } else {
                        $name = "";
                    }
                    $message = buildNotificationMessage($name, $perUser, $periodSummaryLine, $sendPeriodStartSummaryOnly);
                    if ($message === "") {
                        continue;
                    }

                    $data = array(
                        'chat_id' => $telegram['chatId'],
                        'text' => mb_convert_encoding($message, 'UTF-8', 'auto')
                    );

                    $data_string = json_encode($data);

                    $ch = curl_init('https://api.telegram.org/bot' . $telegram['botToken'] . '/sendMessage');
                    curl_setopt($ch, CURLOPT_CUSTOMREQUEST, "POST");
                    curl_setopt($ch, CURLOPT_POSTFIELDS, $data_string);
                    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
                    curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 5);
                    curl_setopt($ch, CURLOPT_TIMEOUT, 15);
                    curl_setopt(
                        $ch,
                        CURLOPT_HTTPHEADER,
                        array(
                            'Content-Type: application/json',
                            'Content-Length: ' . strlen($data_string)
                        )
                    );

                    $result = curl_exec($ch);
                    if ($result === false) {
                        echo "Error sending notifications: " . curl_error($ch) . "<br />";
                    } else {
                        echo "Telegram Notifications sent<br />";
                    }

                    unset($ch);
                }
            }


            // PushPlus notifications if enabled
            if ($pushplusNotificationsEnabled) {
                foreach ($notify as $payerUserId => $perUser) {
                    // Get name of user from household table
                    $stmt = $db->prepare('SELECT * FROM household WHERE id = :id AND user_id = :ownerId');
                    $stmt->bindValue(':id', $payerUserId, SQLITE3_INTEGER);
                    $stmt->bindValue(':ownerId', $userId, SQLITE3_INTEGER);
                    $result = $stmt->execute();
                    $user = $result->fetchArray(SQLITE3_ASSOC);

                    // Build Message Content
                    $name = $user['name'] ?? "";
                    $messageContent = buildNotificationMessage($name, $perUser, $periodSummaryLine, $sendPeriodStartSummaryOnly);
                    if ($messageContent === "") {
                        continue;
                    }

                    // Prepare PushPlus Data
                    $data = array(
                        'token' => $pushplus['token'],
                        'title' => '订阅续期提醒 - Wallos',
                        'content' => mb_convert_encoding($messageContent, 'UTF-8', 'auto'),
                        'template' => 'json'
                    );

                    $data_string = json_encode($data);

                    $ch = curl_init('https://www.pushplus.plus/send');
                    curl_setopt($ch, CURLOPT_CUSTOMREQUEST, "POST");
                    curl_setopt($ch, CURLOPT_POSTFIELDS, $data_string);
                    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
                    curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 5);
                    curl_setopt($ch, CURLOPT_TIMEOUT, 15);
                    curl_setopt(
                        $ch,
                        CURLOPT_HTTPHEADER,
                        array(
                            'Content-Type: application/json'
                        ),
                    );

                    $result = curl_exec($ch);
                    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);

                    if ($result === false) {
                        echo "Error sending PushPlus notifications: " . curl_error($ch) . "<br />";
                    } else {
                        $resultData = json_decode($result, true);
                        if (isset($resultData['code']) && $resultData['code'] == 200) {
                            echo "PushPlus Notifications sent successfully<br />";
                        } else {
                            $errorMsg = isset($resultData['msg']) ? $resultData['msg'] : 'Unknown error';
                            echo "PushPlus API error: " . htmlspecialchars((string) $errorMsg, ENT_QUOTES, 'UTF-8') . "<br />";
                        }
                    }
                    unset($ch);
                }
            }

            // Mattermost notifications if enabled
            if ($mattermostNotificationsEnabled) {
                $ssrf = is_url_safe_for_ssrf($mattermost['webhook_url'], $db, $userId);
                if (!$ssrf) {
                    echo "SSRF attempt detected for Mattermost webhook URL. Notifications not sent.<br />";
                } else {
                    foreach ($notify as $payerUserId => $perUser) {
                        // Get name of user from household table
                        $stmt = $db->prepare('SELECT * FROM household WHERE id = :id AND user_id = :ownerId');
                        $stmt->bindValue(':id', $payerUserId, SQLITE3_INTEGER);
                        $stmt->bindValue(':ownerId', $userId, SQLITE3_INTEGER);
                        $result = $stmt->execute();
                        $user = $result->fetchArray(SQLITE3_ASSOC);

                        // Build Message Content
                        $name = $user['name'] ?? "";
                        $messageContent = buildNotificationMessage($name, $perUser, $periodSummaryLine, $sendPeriodStartSummaryOnly);
                        if ($messageContent === "") {
                            continue;
                        }
                        // Prepare Mattermost Data
                        $webhook_url = $mattermost['webhook_url'];
                        $data = array(
                            'username' => $mattermost['bot_username'],
                            'icon_emoji' => $mattermost['bot_icon_emoji'],
                            'text' => mb_convert_encoding($messageContent, 'UTF-8', 'auto'),
                        );

                        $data_string = json_encode($data);

                        $ch = curl_init();
                        curl_setopt($ch, CURLOPT_URL, $webhook_url);
                        curl_setopt($ch, CURLOPT_CUSTOMREQUEST, "POST");
                        curl_setopt($ch, CURLOPT_POSTFIELDS, $data_string);
                        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
                        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 5);
                        curl_setopt($ch, CURLOPT_TIMEOUT, 15);
                        curl_setopt(
                            $ch,
                            CURLOPT_HTTPHEADER,
                            array(
                                'Content-Type: application/json'
                            ),
                        );
                        curl_setopt($ch, CURLOPT_RESOLVE, ["{$ssrf['host']}:{$ssrf['port']}:{$ssrf['ip']}"]);

                        $result = curl_exec($ch);
                        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);

                        if ($result === false) {
                            echo "Error sending Mattermost notifications: " . curl_error($ch) . "<br />";
                        } else {
                            $resultData = json_decode($result, true);
                            if (isset($resultData['code']) && $resultData['code'] == 200) {
                                echo "Mattermost Notifications sent successfully<br />";
                            } else {
                                $errorMsg = isset($resultData['msg']) ? $resultData['msg'] : 'Unknown error';
                                echo "Mattermost API error: " . htmlspecialchars((string) $errorMsg, ENT_QUOTES, 'UTF-8') . "<br />";
                            }
                        }
                        unset($ch);
                    }
                }
            }

            // Pushover notifications if enabled
            if ($pushoverNotificationsEnabled) {
                foreach ($notify as $payerUserId => $perUser) {
                    // Get name of user from household table
                    $stmt = $db->prepare('SELECT * FROM household WHERE id = :id AND user_id = :ownerId');
                    $stmt->bindValue(':id', $payerUserId, SQLITE3_INTEGER);
                    $stmt->bindValue(':ownerId', $userId, SQLITE3_INTEGER);
                    $result = $stmt->execute();
                    $user = $result->fetchArray(SQLITE3_ASSOC);

                    if ($user['name']) {
                        $name = $user['name'];
                    } else {
                        $name = "";
                    }
                    $message = buildNotificationMessage($name, $perUser, $periodSummaryLine, $sendPeriodStartSummaryOnly);
                    if ($message === "") {
                        continue;
                    }

                    $ch = curl_init();
                    curl_setopt($ch, CURLOPT_URL, "https://api.pushover.net/1/messages.json");
                    curl_setopt($ch, CURLOPT_POST, 1);
                    curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query([
                        'token' => $pushover['token'],
                        'user' => $pushover['user_key'],
                        'message' => $message,
                    ]));
                    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
                    curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 5);
                    curl_setopt($ch, CURLOPT_TIMEOUT, 15);

                    $result = curl_exec($ch);

                    if ($result === false) {
                        echo "Error sending notifications: " . curl_error($ch) . "<br />";
                    } else {
                        echo "Pushover Notifications sent<br />";
                    }

                    unset($ch);
                }
            }

            // Ntfy notifications if enabled
            if ($ntfyNotificationsEnabled) {
                $ssrf = is_url_safe_for_ssrf($ntfy['host'], $db, $userId);
                if (!$ssrf) {
                    echo "SSRF attempt detected for Ntfy host URL. Notifications not sent.<br />";
                } else {
                    foreach ($notify as $payerUserId => $perUser) {
                        // Get name of user from household table
                        $stmt = $db->prepare('SELECT * FROM household WHERE id = :id AND user_id = :ownerId');
                        $stmt->bindValue(':id', $payerUserId, SQLITE3_INTEGER);
                        $stmt->bindValue(':ownerId', $userId, SQLITE3_INTEGER);
                        $result = $stmt->execute();
                        $user = $result->fetchArray(SQLITE3_ASSOC);

                        $name = $user['name'] ?? "";
                        $message = buildNotificationMessage($name, $perUser, $periodSummaryLine, $sendPeriodStartSummaryOnly);
                        if ($message === "") {
                            continue;
                        }

                        $customheaders = webhook_custom_headers($ntfy["headers"]);

                        $ch = curl_init();

                        $ntfyHost = rtrim($ntfy["host"], '/');
                        $ntfyTopic = $ntfy['topic'];

                        curl_setopt($ch, CURLOPT_URL, $ntfyHost . '/' . $ntfyTopic);
                        curl_setopt($ch, CURLOPT_POST, 1);
                        curl_setopt($ch, CURLOPT_POSTFIELDS, $message);
                        $ntfyHeaders = array_merge(['Content-Type: text/plain; charset=utf-8'], $customheaders);
                        curl_setopt($ch, CURLOPT_HTTPHEADER, $ntfyHeaders);
                        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
                        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 5);
                        curl_setopt($ch, CURLOPT_TIMEOUT, 15);

                        if ($ntfy['ignore_ssl']) {
                            curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
                            curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, false);
                        }
                        curl_setopt($ch, CURLOPT_RESOLVE, ["{$ssrf['host']}:{$ssrf['port']}:{$ssrf['ip']}"]);

                        $response = curl_exec($ch);

                        if ($response === false) {
                            echo "Error sending notifications: " . curl_error($ch) . "<br />";
                        } else {
                            echo "Ntfy Notifications sent<br />";
                        }

                        unset($ch);
                    }
                }
            }

            // Webhook notifications if enabled
            if ($webhookNotificationsEnabled) {
                $ssrf = is_url_safe_for_ssrf($webhook['url'], $db, $userId);
                if (!$ssrf) {
                    echo "SSRF attempt detected for webhook URL. Notifications not sent.<br />";;
                } else {
                    foreach ($notify as $payerUserId => $perUser) {
                        // Get name of user from household table
                        $stmt = $db->prepare('SELECT * FROM household WHERE id = :id AND user_id = :ownerId');
                        $stmt->bindValue(':id', $payerUserId, SQLITE3_INTEGER);
                        $stmt->bindValue(':ownerId', $userId, SQLITE3_INTEGER);
                        $result = $stmt->execute();
                        $user = $result->fetchArray(SQLITE3_ASSOC);
                
                        if ($user['name']) {
                            $payer = $user['name'];
                        }
                
                        foreach ($perUser as $subscription) {
                            // Ensure the payload is reset for each subscription
                            $payload = $webhook['payload'];
                            $payload = str_replace("{{days_until}}", $days, $payload);
                            $payload = str_replace("{{subscription_name}}", $subscription['name'], $payload);
                            $payload = str_replace("{{subscription_price}}", $subscription['formatted_price'], $payload);
                            $payload = str_replace("{{subscription_currency}}", $subscription['currency'], $payload);
                            $payload = str_replace("{{subscription_category}}", $subscription['category'], $payload);
                            $payload = str_replace("{{subscription_payer}}", $payer, $payload); // Use $payer instead of $subscription['payer']
                            $payload = str_replace("{{subscription_date}}", $subscription['date'], $payload);
                            $payload = str_replace("{{subscription_days_until_payment}}", $subscription['days'], $payload);
                            $payload = str_replace("{{subscription_url}}", $subscription['url'], $payload);
                            $payload = str_replace("{{subscription_notes}}", webhookJsonEscape($subscription['notes']), $payload);
                
                            // Initialize cURL for each subscription
                            $ch = curl_init();
                            curl_setopt($ch, CURLOPT_URL, $webhook['url']);
                            curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $webhook['request_method']);
                            curl_setopt($ch, CURLOPT_POSTFIELDS, $payload);
                
                            // Add headers if they exist
                            $customheaders = webhook_headers_with_content_type(webhook_custom_headers($webhook['headers']), $payload);
                            if (!empty($customheaders)) {
                                curl_setopt($ch, CURLOPT_HTTPHEADER, $customheaders);
                            }
                
                            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
                            curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 5);
                            curl_setopt($ch, CURLOPT_TIMEOUT, 15);
                
                            // Handle SSL settings
                            if ($webhook['ignore_ssl']) {
                                curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
                                curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, false);
                            }
                            curl_setopt($ch, CURLOPT_RESOLVE, ["{$ssrf['host']}:{$ssrf['port']}:{$ssrf['ip']}"]);
                
                            // Execute the cURL request
                            $response = curl_exec($ch);
                            $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
                
                            if ($response === false || $httpCode >= 400) {
                                echo "Error sending notifications: " . curl_error($ch) . "<br />";
                            } else {
                                echo "Webhook Notification sent for subscription: " . $subscription['name'] . "<br />";
                            }

                            unset($ch);
                
                            usleep(1000000); // 1s delay between requests
                        }
                    }
                }
            }

            // Serverchan notifications if enabled
            if ($serverchanNotificationsEnabled) {
                foreach ($notify as $payerUserId => $perUser) {
                    // Get name of user from household table
                    $stmt = $db->prepare('SELECT * FROM household WHERE id = :id AND user_id = :ownerId');
                    $stmt->bindValue(':id', $payerUserId, SQLITE3_INTEGER);
                    $stmt->bindValue(':ownerId', $userId, SQLITE3_INTEGER);
                    $result = $stmt->execute();
                    $user = $result->fetchArray(SQLITE3_ASSOC);

                    $title = translate('wallos_notification', $i18n);
                    $name = $user['name'] ?? "";
                    $message = buildNotificationMessage($name, $perUser, $periodSummaryLine, $sendPeriodStartSummaryOnly);
                    if ($message === "") {
                        continue;
                    }

                    // Build Serverchan request
                    $postdata = http_build_query(array('text' => $title, 'desp' => $message));

                    $sendkey = $serverchan['sendkey'];
                    if (strpos($sendkey, 'sctp') === 0) {
                        preg_match('/^sctp(\d+)t/', $sendkey, $matches);
                        $num = $matches[1] ?? '';
                        $url = "https://{$num}.push.ft07.com/send/{$sendkey}.send";
                    } else {
                        $url = "https://sctapi.ftqq.com/{$sendkey}.send";
                    }

                    $ch = curl_init();
                    curl_setopt($ch, CURLOPT_URL, $url);
                    curl_setopt($ch, CURLOPT_POST, 1);
                    curl_setopt($ch, CURLOPT_POSTFIELDS, $postdata);
                    curl_setopt($ch, CURLOPT_HTTPHEADER, [
                        'Content-Type: application/x-www-form-urlencoded'
                    ]);
                    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
                    curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 5);
                    curl_setopt($ch, CURLOPT_TIMEOUT, 15);

                    $response = curl_exec($ch);
                    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);

                    if ($response === false || $httpCode >= 400) {
                        $errorMessage = $response === false ? curl_error($ch) : $httpCode;
                        unset($ch);
                        echo "Error sending Serverchan notifications: " . $errorMessage . "<br />";
                    } else {
                        unset($ch);
                        echo "Serverchan Notifications sent<br />";
                    }
                }
            }

            // Push notifications if enabled
            if ($pushNotificationsEnabled) {
                $vapidKeys = webpush_get_vapid_keys($db);

                if ($vapidKeys === false) {
                    echo "Push Notifications not sent: could not load this installation's VAPID keys.<br />";
                } else {
                    $adminSettings = wallos_get_admin_settings($db);
                    $pushSubject = !empty($adminSettings['from_email'])
                        ? 'mailto:' . $adminSettings['from_email']
                        : 'mailto:wallos@wallosapp.com';

                    foreach ($notify as $payerUserId => $perUser) {
                        // Get name of user from household table
                        $stmt = $db->prepare('SELECT * FROM household WHERE id = :id AND user_id = :ownerId');
                        $stmt->bindValue(':id', $payerUserId, SQLITE3_INTEGER);
                        $stmt->bindValue(':ownerId', $userId, SQLITE3_INTEGER);
                        $result = $stmt->execute();
                        $user = $result->fetchArray(SQLITE3_ASSOC);

                        $name = $user['name'] ?? "";
                        $message = buildNotificationMessage($name, $perUser, $periodSummaryLine, $sendPeriodStartSummaryOnly);
                        if ($message === "") {
                            continue;
                        }

                        $payload = json_encode([
                            'title' => translate('wallos_notification', $i18n),
                            'body' => $message,
                        ]);

                        // One account, one message, every device it has
                        // registered - not one per payer's own devices, since
                        // a push subscription belongs to whoever is signed
                        // into the account in that browser, not to a
                        // household member.
                        foreach ($pushSubscriptions as $subscription) {
                            $ssrf = is_url_safe_for_ssrf($subscription['endpoint'], $db, $userId);
                            if (!$ssrf) {
                                echo "SSRF attempt detected for a push subscription endpoint. Notification not sent.<br />";
                                continue;
                            }

                            $result = webpush_send($subscription, $payload, $vapidKeys, $pushSubject, 2419200, $ssrf);

                            if ($result['prune']) {
                                // The push service itself has discarded this
                                // subscription (unsubscribed, uninstalled,
                                // cleared site data) - see webpush_send()'s
                                // own comment for why this is never a device
                                // that is merely offline.
                                $pruneStmt = $db->prepare('DELETE FROM push_subscriptions WHERE id = :id');
                                $pruneStmt->bindValue(':id', $subscription['id'], SQLITE3_INTEGER);
                                $pruneStmt->execute();
                                echo "Push subscription gone, removed.<br />";
                            } elseif ($result['success']) {
                                echo "Push Notification sent<br />";
                            } else {
                                // The error is the push service's raw response body, and the endpoint
                                // is chosen by the subscribing user, so it must not reach the page as HTML.
                                echo "Error sending Push notification: " . htmlspecialchars(mb_substr((string) ($result['error'] ?? 'unknown error'), 0, 200), ENT_QUOTES, 'UTF-8') . "<br />";
                            }
                        }
                    }
                }
            }

        } else {
            if (php_sapi_name() !== 'cli') {
                echo "Nothing to notify.<br />";
            }
        }

    }

}