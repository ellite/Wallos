<?php
/*
This API Endpoint accepts POST requests only.
It receives the following parameters:
- api_key: the API key of the user (must be user ID 1 / admin).
- job: one of the maintenance jobs on the admin page: checkforupdates,
  sendnotifications, sendcancellationnotifications, sendresetpasswordemails,
  sendverificationemails, updateexchange, updatenextpayment,
  storetotalyearlycost or generaterecommendations.

It runs the job and returns:
- success: whether the job ran (boolean).
- output: what the job printed, as plain text (string).
*/

require_once '../../includes/api_admin.php';

$jobs = [
    'checkforupdates', 'sendnotifications', 'sendcancellationnotifications',
    'sendresetpasswordemails', 'sendverificationemails', 'updateexchange',
    'updatenextpayment', 'storetotalyearlycost', 'generaterecommendations',
];
$job = (string) ($_POST['job'] ?? '');

if (!in_array($job, $jobs, true)) {
    wallos_api_admin_fail('Invalid job', 'Unknown job.');
}

define('WALLOS_ADMIN_JOB', true);

// Jobs print as they go and some end with die(), so the answer is put together on the way out.
$level = ob_get_level();
ob_start();
register_shutdown_function(function () use ($level) {
    $output = '';
    while (ob_get_level() > $level) {
        $output = ob_get_clean() . $output;
    }
    $output = preg_replace('/<br\s*\/?>\s*/i', "\n", $output);
    $failed = error_get_last();
    header('Content-Type: application/json; charset=UTF-8');
    echo json_encode([
        'success' => $failed === null || !($failed['type'] & (E_ERROR | E_PARSE | E_CORE_ERROR | E_COMPILE_ERROR)),
        'output' => trim(html_entity_decode(strip_tags($output), ENT_QUOTES, 'UTF-8')),
    ], JSON_INVALID_UTF8_SUBSTITUTE);
});

chdir(__DIR__ . '/../../endpoints/cronjobs');
require __DIR__ . '/../../endpoints/cronjobs/' . $job . '.php';
