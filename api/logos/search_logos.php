<?php
/*
Parameters:
- search: what to look for.
- source: web (default; DuckDuckGo, then Brave), duckduckgo, brave, icons (selfh.st and
  Dashboard Icons), selfhst, dashboardicons or google (needs a SerpAPI key).

Returns: results, a list with thumbnail and image URLs, or error.
Pass the chosen image URL to set_subscriptions.php as logo_url.
*/

require_once '../../includes/api_bridge.php';

// The web endpoint, and what it calls this source.
[$handler, $webSource] = wallos_bridge_choice($_GET['source'] ?? 'web', [
    'web' => ['search.php', 'all'],
    'duckduckgo' => ['search.php', 'duckduckgo'],
    'brave' => ['search.php', 'brave'],
    'icons' => ['icon_search.php', 'all'],
    'selfhst' => ['icon_search.php', 'selfhst'],
    'dashboardicons' => ['icon_search.php', 'dashboardicons'],
    'google' => ['google_search.php', 'all'],
], 'source');
$_GET['source'] = $webSource;

require wallos_bridge_to('logos/' . $handler);
