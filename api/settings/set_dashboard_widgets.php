<?php
/*
This API Endpoint accepts POST requests only.
It receives the following parameters:
- api_key: the API key of the user (string, required; or the X-API-Key or
  Authorization: Bearer header).
- widgets: every dashboard widget once, in the order to show them, each as
  {"widget_id": string, "enabled": boolean}. The ids are overdue, upcoming, ai,
  monthly_budget, period_budget, subscriptions and savings. Send a JSON body.

get_settings.php returns the saved order as "dashboard_widgets", null until one
has been saved.

It returns a JSON object with success and message.
*/

require_once '../../includes/api_bridge.php';

require wallos_bridge_to('settings/dashboard_widgets.php');
