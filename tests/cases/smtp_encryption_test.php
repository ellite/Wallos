<?php
require_once WALLOS_ROOT . '/libs/PHPMailer/PHPMailer.php';

wallos_test('all email paths honor the selected SMTP encryption (#956)', function () {
    foreach (['endpoints/cronjobs/sendverificationemails.php', 'endpoints/cronjobs/sendresetpasswordemails.php',
        'endpoints/cronjobs/sendcancellationnotifications.php', 'endpoints/cronjobs/sendnotifications.php',
        'endpoints/notifications/testemailnotifications.php'] as $path) {
        $source = file_get_contents(WALLOS_ROOT . '/' . $path);
        preg_match('/if \((?:\$encryption|\$email\[\x27encryption\x27\]) != "none"\) \{[^}]+\}(?: else \{[^}]+\})?/', $source, $match);
        assert_true(isset($match[0]), $path . ' encryption configuration found');
        foreach (['none', 'tls', 'ssl'] as $mode) {
            $mail = new PHPMailer\PHPMailer\PHPMailer();
            $encryption = $mode;
            $email = ['encryption' => $mode];
            eval($match[0]);
            assert_same($mode === 'none' ? false : $mode, $mail->SMTPSecure, $path . ' selected encryption');
            if ($mode === 'none') {
                assert_same(false, $mail->SMTPAutoTLS, $path . ' does not silently upgrade to STARTTLS');
            }
        }
    }
});
