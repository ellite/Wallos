<?php

// "Stay logged in" tokens were stored readable, and the Docker image served the
// journal SQLite writes them to (GHSA-xm63-h555-wm8r). Any of them may have
// been copied, and from now on only a digest is stored, so all of them end.

$db->exec('DELETE FROM login_tokens');
