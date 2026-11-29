<?php

$db->exec("ALTER TABLE user ADD COLUMN local_password_set INTEGER DEFAULT 1 CHECK (local_password_set IN (0, 1))");
// Old OIDC users may have been auto-created OR linked to a local account.
// Their hashes cannot tell us which: retain their credentials and require
// the current password, but show recovery guidance until a password is set.
$db->exec("UPDATE user SET local_password_set = NULL WHERE oidc_sub IS NOT NULL AND oidc_sub != ''");
