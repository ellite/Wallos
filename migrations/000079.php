<?php

$db->exec("CREATE TABLE IF NOT EXISTS wxpusher_notifications (
    user_id INTEGER PRIMARY KEY REFERENCES user(id) ON DELETE CASCADE,
    enabled INTEGER NOT NULL DEFAULT 0,
    spt TEXT NOT NULL
)");
