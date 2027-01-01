<?php
/*
  TrustedRouter, an AI provider wired the same way as OpenRouter: an
  OpenAI-compatible API with a fixed address, so it needs an API key and no host.

  No request is made here. These cases check what is saved, and that every path
  that accepts a provider accepts this one and sends it to the right address.
*/

function ai_trustedrouter_source($path)
{
    return file_get_contents(WALLOS_ROOT . '/' . $path);
}

wallos_test('a TrustedRouter provider is saved with its key and without a host', function () {
    require_once WALLOS_ROOT . '/includes/ai_settings.php';
    require_once WALLOS_ROOT . '/includes/i18n/getlang.php';
    require WALLOS_ROOT . '/includes/i18n/en.php';
    $db = wallos_test_open_database();
    $provider = ['id' => 0, 'ai_type' => 'trustedrouter', 'api_key' => 'test-key',
        'model' => 'deepseek/deepseek-v4-flash', 'ollama_host' => 'https://ignored.example.com'];
    $data = ['providers' => [$provider], 'active_provider' => 0, 'ai_enabled' => true, 'ai_run_schedule' => 'weekly'];

    $checked = ai_validate_providers($data, $db, $i18n, 1);
    assert_same('trustedrouter', $checked[0]['ai_type'], 'the type is accepted');
    assert_same('test-key', $checked[0]['api_key'], 'its key is kept');
    assert_same('', $checked[0]['ollama_host'], 'no host is stored, the address is fixed');

    $ids = ai_store_providers($db, 1, $checked, 0, true, 'weekly');
    assert_same('', ai_stored_key($db, 1, $ids[0], 'openrouter', ''), 'its key is not handed to another provider');
    assert_same('test-key', ai_stored_key($db, 1, $ids[0], 'trustedrouter', ''), 'and is reused for this one');

    $data['providers'][0]['api_key'] = '';
    $refused = null;
    try {
        ai_validate_providers($data, $db, $i18n, 1);
    } catch (InvalidArgumentException $error) {
        $refused = $error->getMessage();
    }
    assert_same(translate('invalid_api_key', $i18n), $refused, 'an empty key is refused');
    $db->close();
});

wallos_test('every path that takes an AI provider sends TrustedRouter to its own address', function () {
    foreach (['includes/ai_client.php', 'endpoints/cronjobs/generaterecommendations.php'] as $path) {
        $source = ai_trustedrouter_source($path);
        assert_contains("['chatgpt', 'gemini', 'openrouter', 'trustedrouter', 'ollama', 'openai-compatible']", $source,
            $path . ' accepts the type');
        assert_contains("['chatgpt', 'openrouter', 'trustedrouter', 'openai-compatible']", $source,
            $path . ' reads the OpenAI answer shape');

        $branch = (string) strstr($source, "} elseif (\$type === 'trustedrouter') {");
        $branch = (string) strstr($branch, ']));', true);
        assert_contains("'https://api.trustedrouter.com/v1/chat/completions'", $branch, $path . ' posts to TrustedRouter');
        assert_contains("'X-Title: Wallos'", $branch, $path . ' names the app there');
        assert_same(1, substr_count($source, 'X-Title'), $path . ' names the app to no other provider');
    }

    $source = ai_trustedrouter_source('endpoints/ai/fetch_models.php');
    assert_contains("\$trustedrouterModelsApiUrl = 'https://api.trustedrouter.com/v1/models';", $source, 'the model list address');
    assert_contains("in_array(\$aiType, ['chatgpt', 'gemini', 'openrouter', 'trustedrouter'])", $source, 'the model list needs a key');
    assert_contains('<option value="trustedrouter"', ai_trustedrouter_source('settings.php'), 'the settings page offers it');
});
