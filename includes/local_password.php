<?php

function wallos_profile_password_error($user, $currentPassword)
{
    if ($user && isset($user['local_password_set']) && (int) $user['local_password_set'] === 0) {
        return 'oidc_password_managed';
    }
    // NULL is an older OIDC account whose password history is unknown.
    // It must still prove knowledge of the current password.
    if (!$user || $currentPassword === '' || !password_verify($currentPassword, $user['password'])) {
        return 'current_password_incorrect';
    }
    return null;
}
