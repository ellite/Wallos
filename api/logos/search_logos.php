<?php
/*
Parameters:
- search: what to look for.
- source: web (default), icons (selfh.st and Dashboard Icons) or google (needs a SerpAPI key).

Returns: results, a list with thumbnail and image URLs, or error.
Pass the chosen image URL to set_subscriptions.php as logo_url.
*/

require_once '../../includes/api_bridge.php';

$handler = wallos_bridge_choice($_GET['source'] ?? 'web', [
    'web' => 'search.php',
    'icons' => 'icon_search.php',
    'google' => 'google_search.php',
], 'source');

require wallos_bridge_to('logos/' . $handler);
