<?php
/*
  A public demo instance (DEMO_MODE) is open to anyone who has its sign-in. The
  web pages already refuse what would lock the others out or wipe the demo; the
  API has to say no to the same things, or the app (which only uses the API)
  can do them anyway.
*/

function wallos_demo_mode()
{
    return (bool) getenv('DEMO_MODE');
}

/** Ends the request with a refusal when this is a demo instance. */
function wallos_api_refuse_in_demo_mode()
{
    if (!wallos_demo_mode()) {
        return;
    }

    http_response_code(403);
    header('Content-Type: application/json; charset=UTF-8');
    echo json_encode([
        'success' => false,
        'title' => 'Not available on Demo Mode',
        'code' => 'demo_mode',
        'message' => 'Not available on Demo Mode',
    ]);
    exit;
}
