<?php
require_once __DIR__ . '/../../includes/http_client.php';
use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\SMTP;
use PHPMailer\PHPMailer\Exception;

require_once 'validate.php';
require_once __DIR__ . '/../../includes/connect_endpoint_crontabs.php';
require_once __DIR__ . '/../../includes/ssrf_helper.php';
require_once __DIR__ . '/../../includes/webhook_helper.php';
require_once __DIR__ . '/../../includes/variable_pricing.php';

require __DIR__ . '/../../libs/PHPMailer/PHPMailer.php';
require __DIR__ . '/../../libs/PHPMailer/SMTP.php';
require __DIR__ . '/../../libs/PHPMailer/Exception.php';

require 'settimezone.php';
require_once __DIR__ . '/../../includes/webhook_headers.php';
require_once __DIR__ . '/../../includes/subscription_payers.php';
require_once __DIR__ . '/../../includes/subscription_categories.php';
require_once __DIR__ . '/../../includes/instance_config.php';

// Get all user ids
$query = "SELECT id, username, language FROM user";
$stmt = $db->prepare($query);
$usersToNotify = $stmt->execute();

function buildCancellationMessage($name, $perUser)
{
    global $i18n;

    if ($name) {
        $message = sprintf(translate('notification_cancellation_intro_named', $i18n), $name) . "\n";
    } else {
        $message = translate('notification_cancellation_intro', $i18n) . "\n";
    }

    foreach ($perUser as $subscription) {
        $message .= sprintf(
            translate('notification_cancellation_line', $i18n),
            $subscription['name'],
            $subscription['price']
        ) . "\n";
    }

    return $message;
}

while ($userToNotify = $usersToNotify->fetchArray(SQLITE3_ASSOC)) {
    $userId = $userToNotify['id'];

    // Load the recipient's own language so the notification is translated per
    // user. The cron context has no session, so $i18n would otherwise stay
    // English for everyone.
    $userLanguage = resolve_language($userToNotify['language'] ?? 'en');
    require __DIR__ . '/../../includes/i18n/' . $userLanguage . '.php';
    if (php_sapi_name() !== 'cli') {
        echo "For user: " . htmlspecialchars((string) $userToNotify['username'], ENT_QUOTES, 'UTF-8', false) . "<br />";
    }

    $emailNotificationsEnabled = false;
    $gotifyNotificationsEnabled = false;
    $telegramNotificationsEnabled = false;
    $pushoverNotificationsEnabled = false;
    $discordNotificationsEnabled = false;
    $ntfyNotificationsEnabled = false;
    $webhookNotificationsEnabled = false;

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

    // Check if webhook notifications are enabled and have cancelation payload set and get the settings
    $query = "SELECT * FROM webhook_notifications WHERE user_id = :userId";
    $stmt = $db->prepare($query);
    $stmt->bindValue(':userId', $userId, SQLITE3_INTEGER);
    $result = $stmt->execute();

    $webhook = [];
    if ($row = $result->fetchArray(SQLITE3_ASSOC)) {
        $webhook['url'] = $row["url"];
        $webhook['headers'] = $row["headers"];
        $webhook['cancelation_payload'] = $row["cancelation_payload"];
        $webhook['ignore_ssl'] = $row["ignore_ssl"];
        $webhook['request_method'] = $row["request_method"];
        $webhookNotificationsEnabled = $row['enabled'] && $row['cancelation_payload'] != "";
    }

    $notificationsEnabled = $emailNotificationsEnabled || $gotifyNotificationsEnabled || $telegramNotificationsEnabled ||
        $pushoverNotificationsEnabled || $discordNotificationsEnabled ||$ntfyNotificationsEnabled || $webhookNotificationsEnabled;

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

        // Get current date to check which subscriptions are set to notify for cancellation
        $currentDate = new DateTime('now');
        $currentDate = $currentDate->format('Y-m-d');

        // One-time purchases have no recurring commitment to cancel, and the
        // subscription form clears their cancellation date, so never notify for them.
        $query = "SELECT * FROM subscriptions WHERE user_id = :user_id AND inactive = :inactive AND cancellation_date = :cancellationDate AND cycle != :oneTimeCycle ORDER BY payer_user_id ASC";
        $stmt = $db->prepare($query);
        $stmt->bindValue(':user_id', $userId, SQLITE3_INTEGER);
        $stmt->bindValue(':inactive', 0, SQLITE3_INTEGER);
        $stmt->bindValue(':cancellationDate', $currentDate, SQLITE3_TEXT);
        $stmt->bindValue(':oneTimeCycle', 5, SQLITE3_INTEGER);
        $resultSubscriptions = $stmt->execute();
        $notificationPriceHistory = load_price_history_index($db, (int) $userId);

        $notify = [];
        $notifyOtherPayers = [];
        $i = 0;
        $currentDate = new DateTime('now');
        while ($rowSubscription = $resultSubscriptions->fetchArray(SQLITE3_ASSOC)) {
            $notifyPrice = effective_subscription_price($rowSubscription, date('Y-m'), $notificationPriceHistory);
            $allPayerIds = getPayersBySubscription($db, [$rowSubscription])[$rowSubscription['id']] ?? [];
            $entry = [
                'name' => $rowSubscription['name'],
                'price' => $notifyPrice . $currencies[$rowSubscription['currency_id']]['symbol'],
                'currency' => $currencies[$rowSubscription['currency_id']]['name'],
                'category' => payerNamesLabel(getCategoriesBySubscription($db, [$rowSubscription])[$rowSubscription['id']] ?? [], array_map(fn($category) => $category['name'], $categories)) ?: $categories[$rowSubscription['category_id']]['name'],
                'payer' => payerNamesLabel($allPayerIds, array_map(fn($member) => $member['name'], $household)) ?: $household[$rowSubscription['payer_user_id']]['name'],
                'date' => $rowSubscription['next_payment'],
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
                $smtpHost = validate_smtp_host($email['smtpAddress'], (int) $email['smtpPort'], $db, $userId);
                if (!$smtpHost) {
                    echo "SSRF attempt detected for SMTP host. Email notifications not sent.<br />";
                } else {
                    $stmt = $db->prepare('SELECT * FROM user WHERE id = :user_id');
                    $stmt->bindValue(':user_id', $userId, SQLITE3_INTEGER);
                    $result = $stmt->execute();
                    $defaultUser = $result->fetchArray(SQLITE3_ASSOC);
                    $defaultEmail = $defaultUser['email'];
                    $defaultName = $defaultUser['username'];

                    foreach ($notifyEmail as $payerUserId => $perUser) {
                        $message = buildCancellationMessage('', $perUser);

                        $smtpAuth = (isset($email["smtpUsername"]) && $email["smtpUsername"] != "") || (isset($email["smtpPassword"]) && $email["smtpPassword"] != "");

                        $mail = new PHPMailer(true);
                        $mail->CharSet = "UTF-8";
                        $mail->isSMTP();
                        $mail->Timeout = 15;

                        $mail->Host = $smtpHost;
                        $mail->SMTPOptions = ['ssl' => ['peer_name' => rtrim($email['smtpAddress'], '.')]];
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

                        $stmt = $db->prepare('SELECT * FROM household WHERE id = :payerId AND user_id = :ownerId');
                        $stmt->bindValue(':payerId', $payerUserId, SQLITE3_INTEGER);
                        $stmt->bindValue(':ownerId', $userId, SQLITE3_INTEGER);
                        $result = $stmt->execute();
                        $user = $result->fetchArray(SQLITE3_ASSOC);

                        // A payer without an address is skipped, except the primary
                        // ones, who have always fallen back to the account's email.
                        if (empty($user['email']) && isset($notifyOtherPayers[$payerUserId]) && !isset($notify[$payerUserId])) {
                            echo "No email set for " . htmlspecialchars((string) ($user['name'] ?? $payerUserId), ENT_QUOTES, 'UTF-8', false) . ", skipped.<br />";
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

                            foreach($list as $value) {
                                $mail->addCC(trim($value));
                            }
                        }

                        $mail->Subject = translate('wallos_cancellation_notification', $i18n);
                        $mail->Body = $message;

                        if ($mail->send()) {
                            echo "Email Notifications sent<br />";
                        } else {
                            echo "Error sending notifications: " . htmlspecialchars((string) $mail->ErrorInfo, ENT_QUOTES, 'UTF-8', false) . "<br />";
                        }
                    }
                }
            }

            // Discord notifications if enabled
            if ($discordNotificationsEnabled) {
                $ssrf = is_url_safe_for_ssrf($discord['webhook_url'], $db, $userId);
                if (!$ssrf) {
                    echo "Discord notification skipped: URL failed SSRF validation.<br />";
                } else {
                    foreach ($notify as $payerUserId => $perUser) {
                        // Get name of user from household table
                        $stmt = $db->prepare('SELECT * FROM household WHERE id = :userId');
                        $stmt->bindValue(':userId', $payerUserId, SQLITE3_INTEGER);
                        $result = $stmt->execute();
                        $user = $result->fetchArray(SQLITE3_ASSOC);

                        $title = translate('wallos_notification', $i18n);

                        $message = buildCancellationMessage($user['name'] ?? '', $perUser);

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

                        wallos_configure_proxy_for($ch);
                        $response = curl_exec($ch);
                        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
                        
                        if ($response === false || $httpCode < 200 || $httpCode >= 300) {
                            echo "Error sending notifications: " . ($response === false ? curl_error($ch) : $httpCode) . "<br />";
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
                    echo "Gotify notification skipped: URL failed SSRF validation.<br />";
                } else {
                    foreach ($notify as $payerUserId => $perUser) {
                        // Get name of user from household table
                        $stmt = $db->prepare('SELECT * FROM household WHERE id = :userId');
                        $stmt->bindValue(':userId', $payerUserId, SQLITE3_INTEGER);
                        $result = $stmt->execute();
                        $user = $result->fetchArray(SQLITE3_ASSOC);

                        $message = buildCancellationMessage($user['name'] ?? '', $perUser);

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

                        wallos_configure_proxy_for($ch);
                        $result = curl_exec($ch);
                        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
                        if ($result === false || $httpCode < 200 || $httpCode >= 300) {
                            echo "Error sending notifications: " . ($result === false ? curl_error($ch) : $httpCode) . "<br />";
                        } else {
                            echo "Gotify Notifications sent<br />";
                        }
                    }
                }
            }

            // Telegram notifications if enabled
            if ($telegramNotificationsEnabled) {
                foreach ($notify as $payerUserId => $perUser) {
                    // Get name of user from household table
                    $stmt = $db->prepare('SELECT * FROM household WHERE id = :userId');
                    $stmt->bindValue(':userId', $payerUserId, SQLITE3_INTEGER);
                    $result = $stmt->execute();
                    $user = $result->fetchArray(SQLITE3_ASSOC);

                    $message = buildCancellationMessage($user['name'] ?? '', $perUser);

                    $data = array(
                        'chat_id' => $telegram['chatId'],
                        'text' => $message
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

                    wallos_configure_proxy_for($ch);
                    $result = curl_exec($ch);
                    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
                    if ($result === false || $httpCode < 200 || $httpCode >= 300) {
                        echo "Error sending notifications: " . ($result === false ? curl_error($ch) : $httpCode) . "<br />";
                    } else {
                        echo "Telegram Notifications sent<br />";
                    }
                }
            }

            // Pushover notifications if enabled
            if ($pushoverNotificationsEnabled) {
                foreach ($notify as $payerUserId => $perUser) {
                    // Get name of user from household table
                    $stmt = $db->prepare('SELECT * FROM household WHERE id = :userId');
                    $stmt->bindValue(':userId', $payerUserId, SQLITE3_INTEGER);
                    $result = $stmt->execute();
                    $user = $result->fetchArray(SQLITE3_ASSOC);

                    $message = buildCancellationMessage($user['name'] ?? '', $perUser);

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

                    wallos_configure_proxy_for($ch);
                    $result = curl_exec($ch);
                    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);

                    if ($result === false || $httpCode < 200 || $httpCode >= 300) {
                        echo "Error sending notifications: " . ($result === false ? curl_error($ch) : $httpCode) . "<br />";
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
                    echo "Ntfy notification skipped: URL failed SSRF validation.<br />";
                } else {
                    foreach ($notify as $payerUserId => $perUser) {
                        // Get name of user from household table
                        $stmt = $db->prepare('SELECT * FROM household WHERE id = :userId');
                        $stmt->bindValue(':userId', $payerUserId, SQLITE3_INTEGER);
                        $result = $stmt->execute();
                        $user = $result->fetchArray(SQLITE3_ASSOC);

                        $message = buildCancellationMessage($user['name'] ?? '', $perUser);

                        $customheaders = webhook_custom_headers($ntfy["headers"]);

                        $ch = curl_init();

                        $ntfyHost = rtrim($ntfy["host"], '/');
                        $ntfyTopic = $ntfy['topic'];

                        curl_setopt($ch, CURLOPT_URL, $ntfyHost . '/' . $ntfyTopic);
                        curl_setopt($ch, CURLOPT_POST, 1);
                        curl_setopt($ch, CURLOPT_POSTFIELDS, $message);
                        curl_setopt($ch, CURLOPT_HTTPHEADER, $customheaders);
                        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
                        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 5);
                        curl_setopt($ch, CURLOPT_TIMEOUT, 15);

                        if ($ntfy['ignore_ssl']) {
                            curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
                            curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, false);
                        }
                        curl_setopt($ch, CURLOPT_RESOLVE, ["{$ssrf['host']}:{$ssrf['port']}:{$ssrf['ip']}"]);

                        wallos_configure_proxy_for($ch);
                        $response = curl_exec($ch);
                        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
                        
                        if ($response === false || $httpCode < 200 || $httpCode >= 300) {
                            echo "Error sending notifications: " . ($response === false ? curl_error($ch) : $httpCode) . "<br />";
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
                    echo "Webhook notification skipped: URL failed SSRF validation.<br />";
                } else {
                    foreach ($notify as $payerUserId => $perUser) {
                        // Get name of user from household table
                        $stmt = $db->prepare('SELECT * FROM household WHERE id = :userId');
                        $stmt->bindValue(':userId', $payerUserId, SQLITE3_INTEGER);
                        $result = $stmt->execute();
                        $user = $result->fetchArray(SQLITE3_ASSOC);
                
                        if ($user['name']) {
                            $payer = $user['name'];
                        }
                
                        foreach ($perUser as $subscription) {
                            // Ensure the payload is reset for each subscription
                            $payload = $webhook['cancelation_payload'];
                            $payload = str_replace("{{subscription_name}}", $subscription['name'], $payload);
                            $payload = str_replace("{{subscription_price}}", $subscription['price'], $payload);
                            $payload = str_replace("{{subscription_currency}}", $subscription['currency'], $payload);
                            $payload = str_replace("{{subscription_category}}", $subscription['category'], $payload);
                            $payload = str_replace("{{subscription_payer}}", $payer, $payload);
                            $payload = str_replace("{{subscription_date}}", $subscription['date'], $payload);
                            $payload = str_replace("{{subscription_url}}", $subscription['url'], $payload);
                            $payload = str_replace("{{subscription_notes}}", webhookJsonEscape($subscription['notes']), $payload);
                
                            // Initialize cURL for each subscription
                            $ch = curl_init();
                            curl_setopt($ch, CURLOPT_URL, $webhook['url']);
                            curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $webhook['request_method']);
                            curl_setopt($ch, CURLOPT_POSTFIELDS, $payload);
                
                            // Add headers if they exist. The same reading as
                            // every other job: this one used to split the field
                            // into lines, so a value that worked here was a
                            // value that ended the other run, and the other way
                            // round.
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
                            wallos_configure_proxy_for($ch);
                            $response = curl_exec($ch);
                            $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
                
                            if ($response === false || $httpCode >= 400) {
                                echo "Error sending cancellation notifications: " . curl_error($ch) . "<br />";
                            } else {
                                echo "Webhook Cancellation Notification sent for subscription: " . htmlspecialchars((string) $subscription['name'], ENT_QUOTES, 'UTF-8', false) . "<br />";
                            }
                            
                            unset($ch);
                
                            usleep(1000000); // 1s delay between requests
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

?>
