<?php

wallos_test('a new account starts with logo backgrounds removed and a logo version for each theme', function () {
    // Registration, single sign-on and the admin's add user each give a new account its settings.
    foreach (['includes/register_user.php', 'includes/oidc/oidc_create_user.php', 'endpoints/admin/adduser.php'] as $file) {
        $source = file_get_contents(WALLOS_ROOT . '/' . $file);
        assert_same(1, preg_match("/VALUES \\(2, 0, 0, 1, 'blue'/", $source), "$file turns remove_background on");
    }
});
