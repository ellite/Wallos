<?php
/*
This API Endpoint accepts POST requests with a JSON body.
- type: chatgpt, gemini, openrouter, trustedrouter, ollama or openai-compatible
- api_key (body): the provider's key. Because of this field, authenticate with the
  X-API-Key header or api_key in the query string.
- ollama_host: for ollama and openai-compatible.

Returns: success and models.
*/

// The body's api_key is the third party's, see includes/api_bridge.php.
$apiKeyOutsideBodyOnly = true;
require_once '../../includes/api_bridge.php';

require wallos_bridge_to('ai/fetch_models.php');
