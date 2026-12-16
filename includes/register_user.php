<?php
/**
 * Creating an account, for the registration page and for the apps' endpoint
 * (api/users/register.php), so that both follow the same rules.
 */

require_once __DIR__ . '/default_names.php';

/** The currencies every account starts with. */
function wallos_registration_currencies()
{
    return [
    ['id' => 1, 'name' => 'Euro', 'symbol' => '€', 'code' => 'EUR'],
    ['id' => 2, 'name' => 'US Dollar', 'symbol' => '$', 'code' => 'USD'],
    ['id' => 3, 'name' => 'Japanese Yen', 'symbol' => '¥', 'code' => 'JPY'],
    ['id' => 4, 'name' => 'Bulgarian Lev', 'symbol' => 'лв', 'code' => 'BGN'],
    ['id' => 5, 'name' => 'Czech Republic Koruna', 'symbol' => 'Kč', 'code' => 'CZK'],
    ['id' => 6, 'name' => 'Danish Krone', 'symbol' => 'kr', 'code' => 'DKK'],
    ['id' => 7, 'name' => 'British Pound Sterling', 'symbol' => '£', 'code' => 'GBP'],
    ['id' => 8, 'name' => 'Hungarian Forint', 'symbol' => 'Ft', 'code' => 'HUF'],
    ['id' => 9, 'name' => 'Polish Zloty', 'symbol' => 'zł', 'code' => 'PLN'],
    ['id' => 10, 'name' => 'Romanian Leu', 'symbol' => 'lei', 'code' => 'RON'],
    ['id' => 11, 'name' => 'Swedish Krona', 'symbol' => 'kr', 'code' => 'SEK'],
    ['id' => 12, 'name' => 'Swiss Franc', 'symbol' => 'Fr', 'code' => 'CHF'],
    ['id' => 13, 'name' => 'Icelandic Króna', 'symbol' => 'kr', 'code' => 'ISK'],
    ['id' => 14, 'name' => 'Norwegian Krone', 'symbol' => 'kr', 'code' => 'NOK'],
    ['id' => 15, 'name' => 'Russian Ruble', 'symbol' => '₽', 'code' => 'RUB'],
    ['id' => 16, 'name' => 'Turkish Lira', 'symbol' => '₺', 'code' => 'TRY'],
    ['id' => 17, 'name' => 'Australian Dollar', 'symbol' => '$', 'code' => 'AUD'],
    ['id' => 18, 'name' => 'Brazilian Real', 'symbol' => 'R$', 'code' => 'BRL'],
    ['id' => 19, 'name' => 'Canadian Dollar', 'symbol' => '$', 'code' => 'CAD'],
    ['id' => 20, 'name' => 'Chinese Yuan', 'symbol' => '¥', 'code' => 'CNY'],
    ['id' => 21, 'name' => 'Hong Kong Dollar', 'symbol' => 'HK$', 'code' => 'HKD'],
    ['id' => 22, 'name' => 'Indonesian Rupiah', 'symbol' => 'Rp', 'code' => 'IDR'],
    ['id' => 23, 'name' => 'Israeli New Sheqel', 'symbol' => '₪', 'code' => 'ILS'],
    ['id' => 24, 'name' => 'Indian Rupee', 'symbol' => '₹', 'code' => 'INR'],
    ['id' => 25, 'name' => 'South Korean Won', 'symbol' => '₩', 'code' => 'KRW'],
    ['id' => 26, 'name' => 'Mexican Peso', 'symbol' => 'Mex$', 'code' => 'MXN'],
    ['id' => 27, 'name' => 'Malaysian Ringgit', 'symbol' => 'RM', 'code' => 'MYR'],
    ['id' => 28, 'name' => 'New Zealand Dollar', 'symbol' => 'NZ$', 'code' => 'NZD'],
    ['id' => 29, 'name' => 'Philippine Peso', 'symbol' => '₱', 'code' => 'PHP'],
    ['id' => 30, 'name' => 'Singapore Dollar', 'symbol' => 'S$', 'code' => 'SGD'],
    ['id' => 31, 'name' => 'Thai Baht', 'symbol' => '฿', 'code' => 'THB'],
    ['id' => 32, 'name' => 'South African Rand', 'symbol' => 'R', 'code' => 'ZAR'],
    ['id' => 33, 'name' => 'Ukrainian Hryvnia', 'symbol' => '₴', 'code' => 'UAH'],
    ['id' => 34, 'name' => 'New Taiwan Dollar', 'symbol' => 'NT$', 'code' => 'TWD'],
    ];
}

function wallos_registration_clean($value)
{
    $value = trim((string) $value);
    $value = stripslashes($value);
    $value = htmlspecialchars($value);
    $value = htmlentities($value);
    return $value;
}

/**
 * Whether anyone may register now: the first account always can, later ones
 * while registrations are open and the user limit is not reached.
 */
function wallos_registration_is_open($db)
{
    $userCount = (int) $db->querySingle('SELECT COUNT(*) FROM user');
    if ($userCount === 0) {
        return true;
    }
    $settings = $db->query('SELECT * FROM admin')->fetchArray(SQLITE3_ASSOC);
    if ((int) ($settings['registrations_open'] ?? 0) === 0) {
        return false;
    }
    $maxUsers = (int) ($settings['max_users'] ?? 0);
    return !($maxUsers > 0 && $userCount >= $maxUsers);
}

/**
 * Makes an account. [$fields] holds username, firstname, lastname, email,
 * password, confirm_password, main_currency (a code) and language.
 *
 * Returns ['errors' => [...]] with any of password_mismatch, username_exists,
 * email_exists, invalid_currency or registration_failed; otherwise
 * ['errors' => [], 'user_id' => int, 'require_validation' => bool].
 */
function wallos_register_user($db, $fields)
{
    $currencies = wallos_registration_currencies();
    $username = wallos_registration_clean($fields['username'] ?? '');
    $firstname = wallos_registration_clean($fields['firstname'] ?? '');
    $lastname = wallos_registration_clean($fields['lastname'] ?? '');
    $email = wallos_registration_clean($fields['email'] ?? '');
    $password = (string) ($fields['password'] ?? '');
    $confirm_password = (string) ($fields['confirm_password'] ?? '');
    $main_currency = (string) ($fields['main_currency'] ?? '');
    $language = (string) ($fields['language'] ?? 'en');
    $avatar = "images/avatars/0.svg";
    $errors = [];

    $main_currency_index = array_search($main_currency, array_column($currencies, 'code'));
    if ($main_currency_index === false) {
        $errors[] = 'invalid_currency';
    } else {
        $main_currency_id = $currencies[$main_currency_index]['id'];
    }

    if ($password != $confirm_password) {
        $errors[] = 'password_mismatch';
    }

    $stmtEmail = $db->prepare("SELECT * FROM user WHERE email = :email");
    $stmtEmail->bindValue(':email', $email, SQLITE3_TEXT);
    if ($stmtEmail->execute()->fetchArray()) {
        $errors[] = 'email_exists';
    }

    $stmtUsername = $db->prepare("SELECT * FROM user WHERE username = :username");
    $stmtUsername->bindValue(':username', $username, SQLITE3_TEXT);
    if ($stmtUsername->execute()->fetchArray()) {
        $errors[] = 'username_exists';
    }

    if ($errors) {
        return ['errors' => $errors];
    }

    $requireValidation = false;

    $query = "INSERT INTO user (username, firstname, lastname, email, password, main_currency, avatar, language, budget, api_key) VALUES (:username, :firstname, :lastname, :email, :password, :main_currency, :avatar, :language, :budget, :api_key)";
    $stmt = $db->prepare($query);
    $hashedPassword = password_hash($password, PASSWORD_DEFAULT);
    $stmt->bindValue(':username', $username, SQLITE3_TEXT);
    $stmt->bindValue(':firstname', $firstname, SQLITE3_TEXT);
    $stmt->bindValue(':lastname', $lastname, SQLITE3_TEXT);
    $stmt->bindValue(':email', $email, SQLITE3_TEXT);
    $stmt->bindValue(':password', $hashedPassword, SQLITE3_TEXT);
    $stmt->bindValue(':main_currency', $main_currency_id, SQLITE3_TEXT);
    $stmt->bindValue(':avatar', $avatar, SQLITE3_TEXT);
    $stmt->bindValue(':language', $language, SQLITE3_TEXT);
    $stmt->bindValue(':budget', 0, SQLITE3_INTEGER);
    $stmt->bindValue(':api_key', bin2hex(random_bytes(32)), SQLITE3_TEXT);
    $result = $stmt->execute();

    if ($result) {

        // Get id of the newly created user
        $userId = $db->lastInsertRowID();

        // Add username as household member for that user
        $query = "INSERT INTO household (name, user_id) VALUES (:name, :user_id)";
        $stmt = $db->prepare($query);
        $stmt->bindValue(':name', $username, SQLITE3_TEXT);
        $stmt->bindValue(':user_id', $userId, SQLITE3_INTEGER);
        $stmt->execute();

        if ($userId > 1) {

            // Add categories for that user
            $query = 'INSERT INTO categories (name, "order", user_id) VALUES (:name, :order, :user_id)';
            $stmt = $db->prepare($query);
            foreach (default_categories($language) as $index => $name) {
                $stmt->bindValue(':name', $name, SQLITE3_TEXT);
                $stmt->bindValue(':order', $index + 1, SQLITE3_INTEGER);
                $stmt->bindValue(':user_id', $userId, SQLITE3_INTEGER);
                $stmt->execute();
            }

            // Add payment methods for that user
            $query = 'INSERT INTO payment_methods (name, icon, "order", user_id) VALUES (:name, :icon, :order, :user_id)';
            $stmt = $db->prepare($query);
            foreach (default_payment_methods($language) as $index => $payment_method) {
                $stmt->bindValue(':name', $payment_method['name'], SQLITE3_TEXT);
                $stmt->bindValue(':icon', $payment_method['icon'], SQLITE3_TEXT);
                $stmt->bindValue(':order', $index + 1, SQLITE3_INTEGER);
                $stmt->bindValue(':user_id', $userId, SQLITE3_INTEGER);
                $stmt->execute();
            }

            // Add currencies for that user
            $query = "INSERT INTO currencies (name, symbol, code, rate, user_id) VALUES (:name, :symbol, :code, :rate, :user_id)";
            $stmt = $db->prepare($query);
            foreach ($currencies as $currency) {
                $stmt->bindValue(':name', $currency['name'], SQLITE3_TEXT);
                $stmt->bindValue(':symbol', $currency['symbol'], SQLITE3_TEXT);
                $stmt->bindValue(':code', $currency['code'], SQLITE3_TEXT);
                $stmt->bindValue(':rate', 1, SQLITE3_FLOAT);
                $stmt->bindValue(':user_id', $userId, SQLITE3_INTEGER);
                $stmt->execute();
            }

            // Retrieve main currency id
            $query = "SELECT id FROM currencies WHERE code = :code AND user_id = :user_id";
            $stmt = $db->prepare($query);
            $stmt->bindValue(':code', $main_currency, SQLITE3_TEXT);
            $stmt->bindValue(':user_id', $userId, SQLITE3_INTEGER);
            $result = $stmt->execute();
            $currency = $result->fetchArray(SQLITE3_ASSOC);

            // Update user main currency
            $query = "UPDATE user SET main_currency = :main_currency WHERE id = :user_id";
            $stmt = $db->prepare($query);
            $stmt->bindValue(':main_currency', $currency['id'], SQLITE3_INTEGER);
            $stmt->bindValue(':user_id', $userId, SQLITE3_INTEGER);
            $stmt->execute();

            // Add settings for that user
            $query = "INSERT INTO settings (dark_theme, monthly_price, convert_currency, remove_background, color_theme, hide_disabled, user_id, disabled_to_bottom, show_original_price, mobile_nav, week_starts_sunday) 
                      VALUES (2, 0, 0, 1, 'blue', 0, :user_id, 0, 0, 0, 0)";
            $stmt = $db->prepare($query);
            $stmt->bindValue(':user_id', $userId, SQLITE3_INTEGER);
            $stmt->execute();

            // If email verification is required add the user to the email_verification table
            $query = "SELECT * FROM admin";
            $stmt = $db->prepare($query);
            $result = $stmt->execute();
            $settings = $result->fetchArray(SQLITE3_ASSOC);

            if ($settings['require_email_verification'] == 1) {
                $query = "INSERT INTO email_verification (user_id, email, token, email_sent) VALUES (:user_id, :email, :token, 0)";
                $stmt = $db->prepare($query);
                $token = bin2hex(random_bytes(32));
                $stmt->bindValue(':user_id', $userId, SQLITE3_INTEGER);
                $stmt->bindValue(':token', $token, SQLITE3_TEXT);
                $stmt->bindValue(':email', $email, SQLITE3_TEXT);
                $stmt->execute();

                $requireValidation = true;
            }
        } else {
            // The first account of an installation adopts the rows
            // createdatabase.php seeded before anybody had stated a
            // language, which is why it is not seeded above. This is the
            // first moment a language is known, so the rows that are
            // still the English default are renamed into it.
            localize_default_names($db, $userId, $language);
        }

        return ['errors' => [], 'user_id' => $userId, 'require_validation' => $requireValidation];
    }

    return ['errors' => ['registration_failed']];
}
