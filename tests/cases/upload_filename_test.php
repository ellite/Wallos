<?php
/*
  The logo and avatar directories are shared by all accounts: two uploads of the
  same name in the same second must not end up in one file.
*/

require_once WALLOS_ROOT . '/includes/upload_filename.php';

wallos_test('two uploads never share a file name', function () {
    $names = [];
    for ($i = 0; $i < 50; $i++) {
        $names[] = wallos_upload_filename('Netflix', 'png');
    }
    assert_same(50, count(array_unique($names)), 'same label, same second');
    assert_true((bool) preg_match('/^\d+-Netflix-[0-9a-f]{16}\.png$/', $names[0]), 'time, label and random part');
    assert_true((bool) preg_match('/^\d+-payments-[0-9a-f]{16}\.jpg$/', wallos_upload_filename('', 'jpg', 'payments')),
        'a name with no usable characters');
    assert_true(strlen(wallos_upload_filename(str_repeat('a', 500), 'webp', 'avatars')) < 150, 'a long name still fits');
});

wallos_test('every upload takes its name from one place', function () {
    foreach (['api/subscriptions/set_subscriptions.php', 'endpoints/subscription/add.php', 'endpoints/payments/add.php',
        'api/payment_methods/set_payment_methods.php', 'endpoints/user/save_user.php'] as $path) {
        $source = file_get_contents(WALLOS_ROOT . '/' . $path);
        assert_contains('$fileName = wallos_upload_filename(', $source, $path);
        assert_true(!preg_match('/\$fileName = (time\(\)|\$timestamp)/', $source), "$path builds no name from the time alone");
    }
});
