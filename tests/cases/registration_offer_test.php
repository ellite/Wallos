<?php
require_once WALLOS_ROOT . '/includes/registration_offer.php';

wallos_test('registration is offered on a server without users, closed or not', function () {
    assert_same(true, wallos_registration_offered(true, false, 0, 0), 'first account, registrations closed');
    assert_same(true, wallos_registration_offered(true, false, 0, 1), 'first account, with a user limit');
    assert_same(false, wallos_registration_offered(false, true, 0, 0), 'password login is off');
});

wallos_test('registration is offered on a server with users only when open and not full', function () {
    assert_same(false, wallos_registration_offered(true, false, 2, 0), 'closed');
    assert_same(true, wallos_registration_offered(true, true, 2, 0), 'open, no limit');
    assert_same(true, wallos_registration_offered(true, true, 2, 3), 'open, room left');
    assert_same(false, wallos_registration_offered(true, true, 3, 3), 'open, full');
});
