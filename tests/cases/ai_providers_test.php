<?php
require_once WALLOS_ROOT . '/includes/ai_settings.php';
require_once WALLOS_ROOT . '/includes/ai_client.php';

function ai_test_provider($id = 0, $model = 'first-model')
{
    return ['id' => $id, 'ai_type' => 'chatgpt', 'api_key' => 'test-key', 'model' => $model, 'ollama_host' => ''];
}

wallos_test('AI migration preserves legacy credentials, schedule and disabled state', function () {
    $db = new SQLite3(':memory:');
    $db->enableExceptions(true);
    $db->exec('CREATE TABLE oauth_settings (password_login_disabled INTEGER)');
    require WALLOS_ROOT . '/migrations/000039.php';
    $db->exec("INSERT INTO ai_settings (user_id, type, api_key, model, enabled, run_schedule, last_successful_run)
        VALUES (1, 'chatgpt', 'existing-key', 'existing-model', 0, 'weekly', '2026-11-01 12:00:00'),
               (2, 'gemini', 'other-key', 'other-model', 1, 'monthly', NULL),
               (1, 'openrouter', 'extra-key', 'extra-model', 1, 'monthly', NULL)");
    $before = $db->querySingle('SELECT * FROM ai_settings WHERE user_id = 1', true);
    require WALLOS_ROOT . '/migrations/000071.php';
    $migrated = ai_load_settings($db, 1);
    assert_same(1, $migrated['selected'], 'existing provider is selected even when disabled');
    unset($migrated['selected']);
    assert_same($before, $migrated, 'every existing setting is preserved');
    assert_same('other-model', ai_load_settings($db, 2)['model'], 'migration selects a provider per user');
    assert_same(2, $db->querySingle('SELECT COUNT(*) FROM ai_settings WHERE user_id = 1'), 'legacy duplicate rows are retained');
    assert_same(1, $db->querySingle('SELECT COUNT(*) FROM ai_settings WHERE user_id = 1 AND selected = 1'), 'only the previously used row is selected');
    $db->close();
});

wallos_test('AI providers can coexist, switch, update and be removed without losing credentials', function () {
    $db = wallos_test_open_database();
    $ids = ai_store_providers($db, 1, [ai_test_provider(), ai_test_provider(0, 'second-model')], 0, true, 'weekly');
    assert_same(2, $db->querySingle('SELECT COUNT(*) FROM ai_settings WHERE user_id = 1'), 'both providers saved');
    assert_same('first-model', ai_load_settings($db, 1)['model'], 'first provider active');
    $db->exec("UPDATE ai_settings SET last_successful_run = '2026-11-01 12:00:00' WHERE id = " . $ids[0]);
    ai_store_providers($db, 1, [ai_test_provider($ids[0]), ai_test_provider($ids[1], 'edited-model')], 1, true, 'monthly');
    assert_same('edited-model', ai_load_settings($db, 1)['model'], 'switch selects edited second provider');
    assert_same('2026-11-01 12:00:00', $db->querySingle('SELECT last_successful_run FROM ai_settings WHERE id = ' . $ids[0]), 'saving retains history');
    assert_same(1, $db->querySingle('SELECT COUNT(*) FROM ai_settings WHERE user_id = 1 AND selected = 1 AND enabled = 1'), 'only one provider eligible for cron');
    ai_store_providers($db, 1, [ai_test_provider($ids[0])], 0, false, 'manual');
    assert_same(1, $db->querySingle('SELECT COUNT(*) FROM ai_settings WHERE user_id = 1'), 'removed provider deleted');
    assert_same(0, ai_load_settings($db, 1)['enabled'], 'can disable while retaining selection');
    ai_store_providers($db, 1, [], null, false, 'manual');
    assert_same(null, ai_load_settings($db, 1), 'can remove last provider');
    $db->close();
});

wallos_test('AI provider saves isolate users and roll back failed replacements', function () {
    $db = wallos_test_open_database();
    $ids = ai_store_providers($db, 1, [ai_test_provider()], 0, true, 'weekly');
    $other = ai_store_providers($db, 2, [ai_test_provider(0, 'other-user')], 0, true, 'manual');
    try {
        ai_store_providers($db, 1, [ai_test_provider($other[0], 'stolen')], 0, true, 'weekly');
        assert_true(false, 'foreign provider must be rejected');
    } catch (RuntimeException $error) {
        assert_same('other-user', ai_load_settings($db, 2)['model'], 'other user untouched');
    }
    $db->exec("CREATE TRIGGER reject_ai_save BEFORE INSERT ON ai_settings WHEN NEW.model = 'fail' BEGIN SELECT RAISE(ABORT, 'test failure'); END");
    try {
        ai_store_providers($db, 1, [ai_test_provider($ids[0], 'fail')], 0, true, 'weekly');
        assert_true(false, 'insertion failure must be reported');
    } catch (Throwable $error) {
        assert_same('first-model', ai_load_settings($db, 1)['model'], 'rollback restores active provider and credentials');
    }
    $db->close();
});

wallos_test('AI provider collection validates selection, credentials and schedules before saving', function () {
    // Use the application translation helper for the validation responses.
    require_once WALLOS_ROOT . '/includes/i18n/getlang.php';
    require WALLOS_ROOT . '/includes/i18n/en.php';
    $db = wallos_test_open_database();
    $valid = ['providers' => [ai_test_provider()], 'active_provider' => 0, 'ai_enabled' => true, 'ai_run_schedule' => 'weekly'];
    assert_same('first-model', ai_validate_providers($valid, $db, $i18n, 1)[0]['model'], 'valid provider accepted');
    foreach ([array_replace($valid, ['active_provider' => 2]),
        array_replace($valid, ['providers' => []]),
        array_replace($valid, ['ai_run_schedule' => 'daily']),
        array_replace($valid, ['providers' => [array_replace(ai_test_provider(), ['api_key' => ''])]]),
        array_replace($valid, ['providers' => [array_replace(ai_test_provider(), ['model' => []])]])] as $invalid) {
        try {
            ai_validate_providers($invalid, $db, $i18n, 1);
            assert_true(false, 'invalid settings rejected');
        } catch (InvalidArgumentException $error) {
            assert_true(true, 'invalid settings rejected');
        }
    }
    $db->close();
});

wallos_test('AI provider saves keep a stored key that is left out, but never send it elsewhere', function () {
    $db = wallos_test_open_database();
    $local = ['id' => 0, 'ai_type' => 'openai-compatible', 'api_key' => 'local-key', 'model' => 'm', 'ollama_host' => 'https://one.example.com'];
    $ids = ai_store_providers($db, 1, [ai_test_provider(), $local], 0, true, 'manual');
    assert_same('test-key', ai_stored_key($db, 1, $ids[0], 'chatgpt', ''), 'same cloud provider');
    assert_same('', ai_stored_key($db, 1, $ids[0], 'gemini', ''), 'not for another provider');
    assert_same('', ai_stored_key($db, 2, $ids[0], 'chatgpt', ''), 'not for another user');
    assert_same('local-key', ai_stored_key($db, 1, $ids[1], 'openai-compatible', 'https://one.example.com'), 'same host');
    assert_same('', ai_stored_key($db, 1, $ids[1], 'openai-compatible', 'https://two.example.com'), 'not for another host');

    $kept = ai_test_provider($ids[0]);
    unset($kept['api_key']);
    $checked = ai_validate_providers(['providers' => [$kept], 'active_provider' => 0], $db, [], 1);
    assert_same('test-key', $checked[0]['api_key'], 'validation fills it in');
    $db->close();
});
