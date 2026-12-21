<?php
/*
This API Endpoint accepts POST requests only.
It receives the following parameters:
- api_key: the API key of the user.

Fetches today's exchange rates from the provider configured for the user (see
api/fixer/set_fixer.php), as "Update exchange rates" does in the web app.

It returns a JSON object with success (boolean), title and message (string).
*/

require_once '../../includes/api_bridge.php';

wallos_api_require_post();

// The web endpoint answers in plain text, so that is turned into the usual
// shape on the way out; a callback also covers its early exits.
ob_start(function ($text) {
    $message = trim(htmlspecialchars_decode($text, ENT_QUOTES));

    return json_encode([
        'success' => str_starts_with($message, 'Rates updated'),
        'title' => 'Exchange rates',
        'message' => $message,
    ]);
});

$_POST['force'] = 'true';

require wallos_bridge_to('currency/update_exchange.php');
