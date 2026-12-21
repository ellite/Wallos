<?php

/**
 * Whether the login page links to registration. A server nobody has registered
 * on yet sends its login page to the registration page, closed or not, so the
 * first account can always be made.
 */
function wallos_registration_offered($passwordLogin, $registrationsOpen, $userCount, $maxUsers)
{
    if (!$passwordLogin) {
        return false;
    }
    if ($userCount === 0) {
        return true;
    }

    return $registrationsOpen && !($maxUsers > 0 && $userCount >= $maxUsers);
}
