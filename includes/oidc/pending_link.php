<?php

/*
  Linking a single sign-on identity to an account that already exists here.

  The identity provider vouches for the e-mail address of the person signing in,
  but nothing vouches for the one written on a Wallos account: anyone could give
  their own account a co-worker's address and catch that person's first sign-in.
  So a matching address is not enough. The link waits in the session until the
  account's own password, and second factor if it has one, has been entered.
*/

const WALLOS_OIDC_LINK_SECONDS = 600;

function wallos_oidc_request_link($userId, $sub)
{
    $_SESSION['oidc_link'] = ['userId' => (int) $userId, 'sub' => (string) $sub, 'at' => time()];
}

/** The link waiting for a password in this session, or null. */
function wallos_oidc_pending_link()
{
    $link = $_SESSION['oidc_link'] ?? null;

    return is_array($link) && $link['at'] > time() - WALLOS_OIDC_LINK_SECONDS ? $link : null;
}

/** Call once $userId has fully signed in with their password. */
function wallos_oidc_complete_link($db, $userId)
{
    $link = wallos_oidc_pending_link();
    unset($_SESSION['oidc_link']);
    if ($link === null || $link['userId'] !== (int) $userId) {
        return;
    }

    $stmt = $db->prepare('UPDATE user SET oidc_sub = :sub WHERE id = :id');
    $stmt->bindValue(':sub', $link['sub'], SQLITE3_TEXT);
    $stmt->bindValue(':id', $link['userId'], SQLITE3_INTEGER);
    $stmt->execute();
}
