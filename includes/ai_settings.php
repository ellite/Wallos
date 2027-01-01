<?php

/**
 * The saved key of one of the user's providers, only while it would still go to
 * the same place: same type and, where the user names the server, same host.
 */
function ai_stored_key($db, $userId, $id, $type, $host)
{
    $stmt = $db->prepare('SELECT type, api_key, url FROM ai_settings WHERE id = :id AND user_id = :userId');
    $stmt->bindValue(':id', $id, SQLITE3_INTEGER);
    $stmt->bindValue(':userId', $userId, SQLITE3_INTEGER);
    $row = $stmt->execute()->fetchArray(SQLITE3_ASSOC);
    if (!$row || $row['type'] !== $type) {
        return '';
    }
    if (in_array($type, ['ollama', 'openai-compatible'], true) && trim((string) $row['url']) !== $host) {
        return '';
    }
    return (string) $row['api_key'];
}

// Validate the complete collection before touching saved credentials.
function ai_validate_providers($data, $db, $i18n, $userId)
{
    $fail = function ($key) use ($i18n) {
        throw new InvalidArgumentException(translate($key, $i18n));
    };
    if (!is_array($data) || !isset($data['providers']) || !is_array($data['providers'])
        || !array_is_list($data['providers'])) {
        $fail('error');
    }
    $providers = $data['providers'];
    $active = $data['active_provider'] ?? null;
    if (($providers && (!is_int($active) || !array_key_exists($active, $providers)))
        || (!$providers && (!empty($data['ai_enabled']) || $active !== null))) {
        $fail('fill_mandatory_fields');
    }
    if (!in_array($data['ai_run_schedule'] ?? 'manual', ['manual', 'weekly', 'monthly'], true)) {
        $fail('error');
    }
    $ids = [];
    foreach ($providers as &$provider) {
        if (!is_array($provider)) {
            $fail('error');
        }
        // The API never hands out stored keys, so a caller that leaves api_key out keeps the one on file.
        $keepKey = !array_key_exists('api_key', $provider);
        foreach (['ai_type', 'api_key', 'ollama_host', 'model'] as $field) {
            if (isset($provider[$field]) && !is_string($provider[$field])) {
                $fail('error');
            }
            $provider[$field] = trim($provider[$field] ?? '');
        }
        $id = $provider['id'] ?? 0;
        if (!is_int($id) || $id < 0 || ($id && in_array($id, $ids, true))) {
            $fail('error');
        }
        $ids[] = $id;
        $provider['id'] = $id;
        $type = $provider['ai_type'];
        if (!in_array($type, ['chatgpt', 'gemini', 'openrouter', 'trustedrouter', 'ollama', 'openai-compatible'], true)) {
            $fail('error');
        }
        if ($provider['model'] === '') {
            $fail('fill_mandatory_fields');
        }
        if ($keepKey && $id) {
            $provider['api_key'] = ai_stored_key($db, $userId, $id, $type, $provider['ollama_host']);
        }
        if (in_array($type, ['chatgpt', 'gemini', 'openrouter', 'trustedrouter'], true) && $provider['api_key'] === '') {
            $fail('invalid_api_key');
        }
        if (in_array($type, ['ollama', 'openai-compatible'], true)) {
            $host = $provider['ollama_host'];
            if (!filter_var($host, FILTER_VALIDATE_URL)
                || !in_array(strtolower(parse_url($host, PHP_URL_SCHEME) ?? ''), ['http', 'https'], true)) {
                $fail('invalid_host');
            }
            validate_webhook_url_for_ssrf($host, $db, $i18n, $userId);
        } else {
            $provider['ollama_host'] = '';
        }
        if ($type === 'ollama') {
            $provider['api_key'] = '';
        }
    }
    return $providers;
}

function ai_store_providers($db, $userId, $providers, $active, $enabled, $schedule)
{
    $previousExceptions = $db->enableExceptions(true);
    $inTransaction = false;
    try {
        $db->exec('BEGIN IMMEDIATE');
        $inTransaction = true;
        $stmt = $db->prepare('SELECT * FROM ai_settings WHERE user_id = ?');
        $stmt->bindValue(1, $userId, SQLITE3_INTEGER);
        $result = $stmt->execute();
        $existing = [];
        while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
            $existing[(int) $row['id']] = $row;
        }
        $stmt->close();
        foreach ($providers as $provider) {
            if ($provider['id'] && !isset($existing[$provider['id']])) {
                throw new RuntimeException('Unknown provider');
            }
        }
        $stmt = $db->prepare('DELETE FROM ai_settings WHERE user_id = ?');
        $stmt->bindValue(1, $userId, SQLITE3_INTEGER);
        $stmt->execute();
        $stmt->close();
        $ids = [];
        foreach ($providers as $index => $provider) {
            $old = $existing[$provider['id']] ?? [];
            $stmt = $db->prepare('INSERT INTO ai_settings
                (id, user_id, type, api_key, model, url, enabled, run_schedule, selected, last_successful_run, created_at, updated_at)
                VALUES (:id, :user, :type, :key, :model, :url, :enabled, :schedule, :selected, :last_run, :created, CURRENT_TIMESTAMP)');
            $stmt->bindValue(':id', $provider['id'] ?: null, $provider['id'] ? SQLITE3_INTEGER : SQLITE3_NULL);
            $stmt->bindValue(':user', $userId, SQLITE3_INTEGER);
            $stmt->bindValue(':type', $provider['ai_type'], SQLITE3_TEXT);
            $stmt->bindValue(':key', $provider['api_key'], SQLITE3_TEXT);
            $stmt->bindValue(':model', $provider['model'], SQLITE3_TEXT);
            $stmt->bindValue(':url', $provider['ollama_host'], SQLITE3_TEXT);
            $stmt->bindValue(':enabled', $enabled ? 1 : 0, SQLITE3_INTEGER);
            $stmt->bindValue(':schedule', $schedule, SQLITE3_TEXT);
            $stmt->bindValue(':selected', $index === $active ? 1 : 0, SQLITE3_INTEGER);
            $stmt->bindValue(':last_run', $old['last_successful_run'] ?? null, isset($old['last_successful_run']) ? SQLITE3_TEXT : SQLITE3_NULL);
            $stmt->bindValue(':created', $old['created_at'] ?? date('Y-m-d H:i:s'), SQLITE3_TEXT);
            $stmt->execute();
            $ids[] = $db->lastInsertRowID();
            $stmt->close();
        }
        $db->exec('COMMIT');
        return $ids;
    } catch (Throwable $error) {
        if ($inTransaction) {
            $db->exec('ROLLBACK');
        }
        throw $error;
    } finally {
        @$db->enableExceptions($previousExceptions);
    }
}
