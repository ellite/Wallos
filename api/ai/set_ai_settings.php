<?php
/*
This API Endpoint accepts POST requests with a JSON body, replacing the whole provider list.
- ai_enabled, ai_run_schedule (manual, weekly, monthly), active_provider (index in the list)
- providers: [{id (0 for a new one), ai_type, api_key, model, ollama_host}]
  Leave api_key out of a saved provider to keep its key (same type and host); a new one needs it.
Authenticate with the X-API-Key header or api_key in the query string.

Returns: success, message, enabled and provider_ids.
*/

require_once '../../includes/api_bridge.php';

require wallos_bridge_to('ai/save_settings.php');
