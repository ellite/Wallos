<?php
/*
This API Endpoint accepts POST requests with form data.
- paymentMethodIds[]: the payment method IDs in their new order.

Returns: success and message.
*/

require_once '../../includes/api_bridge.php';

wallos_api_require_post();
if (!isset($_POST['paymentMethodIds']) || !is_array($_POST['paymentMethodIds'])) {
    wallos_api_respond(false, 'Missing parameter', ['message' => 'Send the IDs as paymentMethodIds[].']);
}

require wallos_bridge_to('payments/sort.php');
