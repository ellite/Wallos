<?php

/**
 * The name under which a new picture is stored. The upload directories are
 * shared by all accounts, so a name made of the time and a label alone lets one
 * upload replace another made in the same second; the random part does not.
 *
 * @param string $label     already reduced to characters safe in a file name
 * @param string $extension
 * @param string $kind      "payments" or "avatars", empty for a subscription logo
 */
function wallos_upload_filename($label, $extension, $kind = '')
{
    $parts = [(string) time(), $kind, substr($label, 0, 80), bin2hex(random_bytes(8))];

    return implode('-', array_filter($parts, fn($part) => $part !== '')) . '.' . $extension;
}
