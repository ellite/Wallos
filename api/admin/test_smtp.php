<?php
/*
This API Endpoint accepts POST requests only.
It receives the following parameters:
- api_key: the API key of the user (must be user ID 1 / admin).
- smtp_address, smtp_port, encryption, smtp_username, smtp_password,
  from_email: (all optional) settings to try. Whatever is left out is taken
  from the settings in use.

It sends a test email to the administrator and returns:
- success: whether it was sent (boolean).
- message: what the mail server said when it was not (string).
*/

use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\Exception;

require_once '../../includes/api_admin.php';
require_once '../../includes/ssrf_helper.php';
require_once '../../includes/instance_config.php';
require '../../libs/PHPMailer/PHPMailer.php';
require '../../libs/PHPMailer/SMTP.php';
require '../../libs/PHPMailer/Exception.php';

$settings = wallos_get_admin_settings($db);
foreach (['smtp_address', 'smtp_port', 'encryption', 'smtp_username', 'smtp_password', 'from_email'] as $field) {
    // The mask stands for the stored password.
    if (isset($_POST[$field]) && $_POST[$field] !== '********') {
        $settings[$field] = (string) $_POST[$field];
    }
}

$host = trim((string) ($settings['smtp_address'] ?? ''));
$port = (int) ($settings['smtp_port'] ?? 0);

if ($host === '' || $port < 1 || $port > 65535) {
    wallos_api_admin_fail('Validation error', 'An SMTP address and port are needed.');
}

if (!validate_smtp_host($host, $port, $db, $adminUser['id'])) {
    wallos_api_admin_fail('Security Block', 'Security Error: SMTP host must not target link-local or loopback addresses.');
}

$mail = new PHPMailer(true);
try {
    $mail->CharSet = 'UTF-8';
    $mail->isSMTP();
    $mail->Timeout = 15;
    $mail->Host = $host;
    $mail->Port = $port;
    $mail->SMTPAuth = !empty($settings['smtp_username']) || !empty($settings['smtp_password']);
    if ($mail->SMTPAuth) {
        $mail->Username = (string) $settings['smtp_username'];
        $mail->Password = (string) $settings['smtp_password'];
    }
    $encryption = $settings['encryption'] ?? 'none';
    if ($encryption === 'tls' || $encryption === 'ssl') {
        $mail->SMTPSecure = $encryption;
    } else {
        $mail->SMTPSecure = false;
        $mail->SMTPAutoTLS = false;
    }
    $mail->setFrom($settings['from_email'] ?: 'wallos@wallosapp.com', 'Wallos App');
    $mail->addAddress($adminUser['email'], $adminUser['username']);
    $mail->Subject = 'Wallos';
    $mail->Body = 'Test notification';
    $mail->send();
} catch (Exception $e) {
    wallos_api_admin_fail('Email error', $mail->ErrorInfo ?: $e->getMessage());
}

echo json_encode(['success' => true, 'message' => 'Test email sent.']);
