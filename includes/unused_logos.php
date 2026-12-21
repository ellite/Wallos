<?php

/**
 * The files in the logo folder that no subscription or payment method uses.
 *
 * @param SQLite3 $db
 * @param string  $uploadDir The logo folder, with a trailing slash.
 * @return string[] File names.
 */
function wallos_unused_logos($db, $uploadDir)
{
    $used = [];

    $result = $db->query('SELECT logo, logo_variant FROM subscriptions');
    while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
        $used[$row['logo']] = true;
        $used[$row['logo_variant']] = true;
    }

    $result = $db->query('SELECT icon FROM payment_methods');
    while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
        if (!strstr((string) $row['icon'], 'images/uploads/icons/')) {
            $used[$row['icon']] = true;
        }
    }

    $unused = [];
    foreach (scandir($uploadDir) ?: [] as $file) {
        // Folders, avatars among them, are not logos.
        if (is_file($uploadDir . $file) && !isset($used[$file])) {
            $unused[] = $file;
        }
    }

    return $unused;
}
