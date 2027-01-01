<?php

/**
 * What login_tokens stores for a "stay logged in" token. The token itself is
 * only in the browser's cookie and session, so that a copy of the table cannot
 * be used to sign in. It is 32 random bytes, so a plain digest is enough.
 */
function wallos_hash_login_token($token)
{
    return hash('sha256', (string) $token);
}
