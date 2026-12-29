<?php

require_once __DIR__ . '/http_client.php';

function wxpusher_settings($db, $userId)
{
    $stmt = $db->prepare('SELECT enabled, spt FROM wxpusher_notifications WHERE user_id = :userId');
    $stmt->bindValue(':userId', $userId, SQLITE3_INTEGER);
    return $stmt->execute()->fetchArray(SQLITE3_ASSOC);
}

// An empty password field keeps the current user's token. Never put it back in the form.
function wxpusher_token($db, $userId, $input)
{
    if (!is_string($input)) {
        return null;
    }
    $spt = trim($input);
    if ($spt === '') {
        $spt = wxpusher_settings($db, $userId)['spt'] ?? '';
    }
    return preg_match('/\ASPT_[A-Za-z0-9_-]+\z/', $spt) ? $spt : null;
}

function wxpusher_save($db, $userId, $enabled, $spt)
{
    $stmt = $db->prepare('INSERT OR REPLACE INTO wxpusher_notifications (user_id, enabled, spt)
                          VALUES (:userId, :enabled, :spt)');
    $stmt->bindValue(':userId', $userId, SQLITE3_INTEGER);
    $stmt->bindValue(':enabled', $enabled, SQLITE3_INTEGER);
    $stmt->bindValue(':spt', $spt, SQLITE3_TEXT);
    return (bool) $stmt->execute();
}

// One personal inbox per account. Send a reminder without payer names, prices or subscription details.
function wxpusher_reminder($notify, $periodStart, $i18n)
{
    $lines = [translate('wallos_notification', $i18n)];
    foreach ($notify as $entries) {
        if ($entries) {
            $lines[] = translate('upcoming_payments', $i18n);
            break;
        }
    }
    if ($periodStart) {
        $lines[] = translate('payment_period', $i18n);
    }
    return implode("\n", $lines);
}

function wxpusher_accepted($httpCode, $body)
{
    if ($httpCode !== 200 || !is_string($body)) {
        return false;
    }
    $result = json_decode($body);
    // A successful API request can still contain a rejected recipient.
    if (!is_array($result->data ?? null) || count($result->data) !== 1) {
        return false;
    }
    foreach ([$result, $result->data[0]] as $status) {
        if (($status->code ?? null) !== 1000 || (property_exists($status, 'success') && $status->success !== true)) {
            return false;
        }
    }
    return true;
}

function wxpusher_send($spt, $content)
{
    $ch = curl_init('https://wxpusher.zjiecode.com/api/send/message/simple-push');
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => json_encode(['spt' => $spt, 'content' => $content, 'contentType' => 1]),
        CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT => 15,
    ]);
    wallos_configure_proxy_for($ch);
    $body = curl_exec($ch);
    return wxpusher_accepted(curl_getinfo($ch, CURLINFO_HTTP_CODE), $body);
}
