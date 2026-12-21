<?php

// One-time codes that hand a browser sign-in over to the mobile app.

$db->exec('CREATE TABLE IF NOT EXISTS app_sign_in_codes (
    code_hash TEXT PRIMARY KEY,
    user_id INTEGER NOT NULL,
    challenge TEXT NOT NULL,
    expires_at INTEGER NOT NULL
)');
